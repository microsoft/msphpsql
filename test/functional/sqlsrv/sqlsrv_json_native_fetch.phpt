--TEST--
SQLSRV native json columns, explicit SQLSRV_SQLTYPE_JSON input binding and metadata
--DESCRIPTION--
Runs only when the ODBC driver describes json columns as the native json type.
Covers default fetch as strings, streams and NULL, buffered and forward-only cursors,
explicit json input with each encoding, prepared statement reuse after a server
rejection, and the input-only restriction of SQLSRV_SQLTYPE_JSON.
--SKIPIF--
<?php $jsonRequirement = 'native'; require('skipif_json.inc'); ?>
--FILE--
<?php
require_once('MsCommon.inc');

function check($condition, $message)
{
    if (!$condition) {
        print_r(sqlsrv_errors());
        die("FAILED: $message\n");
    }
}

function errorOf()
{
    $errors = sqlsrv_errors();
    return $errors[0]['SQLSTATE'] . '/' . $errors[0]['code'];
}

$conn = connect(array('CharacterSet' => 'UTF-8'));
$table = 'sqlsrv_json_native';
dropTable($conn, $table);
check(sqlsrv_query($conn, "CREATE TABLE $table (id int, j json, seq int IDENTITY(1,1))") !== false, 'create table');

$unicode = "{\"name\":\"h\u{e9}llo \u{65E5}\u{672C} \u{1F642}\",\"n\":[1,2,3]}";
$large = '{"s":"' . str_repeat('x', 9000) . "\u{1F642}" . '"}';
$ascii = '{"a":true}';

$insert = "INSERT INTO $table (id, j) VALUES (?, ?)";
// default (inferred) text binding into a json column still works
check(sqlsrv_query($conn, $insert, array(1, $unicode)) !== false, 'default text bind');
check(sqlsrv_query($conn, $insert, array(2, array($unicode, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_JSON))) !== false, 'explicit UTF-8');
check(sqlsrv_query($conn, $insert, array(3, array(null, SQLSRV_PARAM_IN, null, SQLSRV_SQLTYPE_JSON))) !== false, 'explicit NULL');
check(sqlsrv_query($conn, $insert, array(4, array($large, SQLSRV_PARAM_IN, null, SQLSRV_SQLTYPE_JSON))) !== false, 'explicit large');
check(sqlsrv_query($conn, $insert, array(5, array($unicode, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_STRING(SQLSRV_ENC_BINARY), SQLSRV_SQLTYPE_JSON))) !== false, 'explicit binary UTF-8 bytes');
check(sqlsrv_query($conn, $insert, array(6, array($ascii, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_STRING(SQLSRV_ENC_CHAR), SQLSRV_SQLTYPE_JSON))) !== false, 'explicit char');
$stream = fopen('php://memory', 'w+b');
fwrite($stream, $large);
rewind($stream);
check(sqlsrv_query($conn, $insert, array(7, array($stream, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_STREAM('UTF-8'), SQLSRV_SQLTYPE_JSON))) !== false, 'explicit stream');
fclose($stream);
// the size of SQLSRV_SQLTYPE_JSON(n) is not enforced on input; the sized and plain forms bind identically
check(sqlsrv_query($conn, $insert, array(8, array($large, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_JSON(1)))) !== false, 'explicit sized 1');
check(sqlsrv_query($conn, $insert, array(9, array($unicode, SQLSRV_PARAM_IN, null, SQLSRV_SQLTYPE_JSON('max')))) !== false, 'explicit sized max');

$expected = array(1 => $unicode, 2 => $unicode, 3 => null, 4 => $large, 5 => $unicode, 6 => $ascii, 7 => $large, 8 => $large, 9 => $unicode);

// metadata comes from the driver
$stmt = sqlsrv_query($conn, "SELECT j, CAST(j AS nvarchar(max)) AS c, (SELECT 1 AS a FOR JSON PATH) AS f FROM $table WHERE id = 1");
$meta = sqlsrv_field_metadata($stmt);
echo "json column: Type ", $meta[0]['Type'] === SQLSRV_SQLTYPE_JSON ? 'SQLSRV_SQLTYPE_JSON' : $meta[0]['Type'], ", Size ", $meta[0]['Size'], "\n";
echo "CAST and FOR JSON columns: ", $meta[1]['Type'], " ", $meta[2]['Type'], "\n";
sqlsrv_free_stmt($stmt);

foreach (array('forward' => array(), 'buffered' => array('Scrollable' => SQLSRV_CURSOR_CLIENT_BUFFERED)) as $mode => $options) {
    $stmt = sqlsrv_query($conn, "SELECT id, j FROM $table ORDER BY id", array(), $options);
    check($stmt !== false, "select $mode");
    $count = 0;
    while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_NUMERIC)) {
        check($row[1] === $expected[$row[0]], "$mode fetch of row {$row[0]}");
        $count++;
    }
    sqlsrv_free_stmt($stmt);
    echo "$mode fetch_array: $count rows exact\n";
}

// sqlsrv_get_field: default type, explicit string encodings and streams
$stmt = sqlsrv_query($conn, "SELECT j FROM $table WHERE id = 2");
sqlsrv_fetch($stmt);
$field = sqlsrv_get_field($stmt, 0);
echo "get_field default: ", gettype($field), " ", stream_get_contents($field) === $unicode ? 'exact' : 'DIFFERENT', "\n";
sqlsrv_free_stmt($stmt);
$stmt = sqlsrv_query($conn, "SELECT j FROM $table WHERE id = 2");
sqlsrv_fetch($stmt);
echo "get_field binary: ", sqlsrv_get_field($stmt, 0, SQLSRV_PHPTYPE_STRING(SQLSRV_ENC_BINARY)) === $unicode ? 'UTF-8 bytes' : 'DIFFERENT', "\n";
sqlsrv_free_stmt($stmt);
$stmt = sqlsrv_query($conn, "SELECT j FROM $table WHERE id = 3", array(), array('Scrollable' => SQLSRV_CURSOR_CLIENT_BUFFERED));
sqlsrv_fetch($stmt);
echo "get_field NULL: ", var_export(sqlsrv_get_field($stmt, 0, SQLSRV_PHPTYPE_STRING('UTF-8')), true), "\n";
sqlsrv_free_stmt($stmt);

// prepared statement reuse: valid, rejected by the server, valid, NULL
$value = '{"step":1}';
$stmt = sqlsrv_prepare($conn, "INSERT INTO $table (id, j) VALUES (10, ?)", array(array(&$value, SQLSRV_PARAM_IN, null, SQLSRV_SQLTYPE_JSON)));
check($stmt !== false, 'prepare');
foreach (array('{"step":1}', 'not json', '42', '[2]', null) as $value) {
    echo "execute ", var_export($value, true), ": ", sqlsrv_execute($stmt) ? 'ok' : errorOf(), "\n";
}
sqlsrv_free_stmt($stmt);
$stmt = sqlsrv_query($conn, "SELECT j FROM $table WHERE id = 10 ORDER BY seq");
$stored = array();
while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_NUMERIC)) {
    $stored[] = var_export($row[0], true);
}
sqlsrv_free_stmt($stmt);
echo "stored: ", implode(' ', $stored), "\n";

// json output parameters need a size in UTF-16 code units
$out = '';
foreach (array('output' => SQLSRV_PARAM_OUT, 'input/output' => SQLSRV_PARAM_INOUT) as $label => $direction) {
    $stmt = sqlsrv_query($conn, "SELECT 1", array(array(&$out, $direction, null, SQLSRV_SQLTYPE_JSON)));
    $errors = sqlsrv_errors();
    echo "$label: ", $stmt === false ? $errors[0]['code'] . ' ' . $errors[0]['message'] : 'ACCEPTED', "\n";
}

dropTable($conn, $table);
sqlsrv_close($conn);
?>
--EXPECT--
json column: Type SQLSRV_SQLTYPE_JSON, Size 0
CAST and FOR JSON columns: -9 -9
forward fetch_array: 9 rows exact
buffered fetch_array: 9 rows exact
get_field default: resource exact
get_field binary: UTF-8 bytes
get_field NULL: NULL
execute '{"step":1}': ok
execute 'not json': 42000/13609
execute '42': 42000/13609
execute '[2]': ok
execute NULL: ok
stored: '{"step":1}' '[2]' NULL
output: -31 An invalid size or precision for parameter 1 was specified.
input/output: -31 An invalid size or precision for parameter 1 was specified.
