--TEST--
SQLSRV json columns keep text binding, string fetch and nvarchar(max) projections with any ODBC driver
--DESCRIPTION--
Runs whenever the server supports the json type, whether or not the ODBC driver
reports the native type. Supplementary characters are placed at the UTF-16
SQLGetData chunk boundaries (1024, 2048 and 4096 units) of the CAST projection.
--SKIPIF--
<?php $jsonRequirement = 'server'; require('skipif_json.inc'); ?>
--FILE--
<?php
require_once('MsCommon.inc');

$conn = connect(array('CharacterSet' => 'UTF-8'));
$table = 'sqlsrv_json_text_controls';
dropTable($conn, $table);
sqlsrv_query($conn, "CREATE TABLE $table (id int, j json)") or die(print_r(sqlsrv_errors(), true));

$offsets = array(1022, 1023, 1024, 2047, 4095);
$expected = array();
foreach ($offsets as $offset) {
    $expected[$offset] = '{"k":"' . str_repeat('a', $offset - 6) . "\u{1F642}" . str_repeat('b', 3000) . '"}';
    // no SQL type: the existing inferred nvarchar binding
    sqlsrv_query($conn, "INSERT INTO $table VALUES (?, ?)", array($offset, $expected[$offset])) or die(print_r(sqlsrv_errors(), true));
}
$short = "{\"name\":\"h\u{e9}llo \u{1F642}\"}";
sqlsrv_query($conn, "INSERT INTO $table VALUES (1, ?), (2, NULL)", array($short)) or die(print_r(sqlsrv_errors(), true));

foreach (array('forward' => array(), 'buffered' => array('Scrollable' => SQLSRV_CURSOR_CLIENT_BUFFERED)) as $mode => $options) {
    $stmt = sqlsrv_query($conn, "SELECT id, CAST(j AS nvarchar(max)) FROM $table WHERE id > 1000 ORDER BY id", array(), $options);
    $results = array();
    while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_NUMERIC)) {
        $same = hash('sha256', $row[1]) === hash('sha256', $expected[$row[0]]);
        $results[] = $row[0] . ($same ? ' ok' : ' MISMATCH');
    }
    sqlsrv_free_stmt($stmt);
    echo "$mode nvarchar(max): ", implode(', ', $results), "\n";

    // a direct json column fetch is a PHP string (or NULL) away from chunk boundaries
    $stmt = sqlsrv_query($conn, "SELECT id, j FROM $table WHERE id < 1000 ORDER BY id", array(), $options);
    $results = array();
    while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_NUMERIC)) {
        $results[] = $row[0] . ' ' . ($row[1] === null ? 'NULL' : ($row[1] === $short ? 'string ok' : 'MISMATCH'));
    }
    sqlsrv_free_stmt($stmt);
    echo "$mode json: ", implode(', ', $results), "\n";
}

$stmt = sqlsrv_query($conn, "SELECT (SELECT id, CAST(j AS nvarchar(max)) AS j FROM $table WHERE id = 1 FOR JSON PATH, WITHOUT_ARRAY_WRAPPER)");
sqlsrv_fetch($stmt);
$meta = sqlsrv_field_metadata($stmt);
echo "FOR JSON: Type ", $meta[0]['Type'], ", ", sqlsrv_get_field($stmt, 0, SQLSRV_PHPTYPE_STRING('UTF-8')) === '{"id":1,"j":"' . str_replace('"', '\"', $short) . '"}' ? 'string ok' : 'MISMATCH', "\n";
sqlsrv_free_stmt($stmt);

dropTable($conn, $table);
sqlsrv_close($conn);
?>
--EXPECT--
forward nvarchar(max): 1022 ok, 1023 ok, 1024 ok, 2047 ok, 4095 ok
forward json: 1 string ok, 2 NULL
buffered nvarchar(max): 1022 ok, 1023 ok, 1024 ok, 2047 ok, 4095 ok
buffered json: 1 string ok, 2 NULL
FOR JSON: Type -9, string ok
