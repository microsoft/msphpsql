--TEST--
SQLSRV sends SQLSRV_SQLTYPE_JSON input parameters as the native json type
--DESCRIPTION--
Runs only when the ODBC driver describes json columns as the native json type.
Values are read back through CAST(... AS nvarchar(max)), so this test does not
depend on fetching json columns natively. Every sized form is bound without a
length limit, so a value longer than the declared size is stored intact.
--SKIPIF--
<?php $jsonRequirement = 'native'; require('skipif_json.inc'); ?>
--FILE--
<?php
require_once('MsCommon.inc');

function lastError()
{
    $errors = sqlsrv_errors();
    return $errors[0]['SQLSTATE'] . ' ' . $errors[0]['code'];
}

$doc = "{\"name\":\"h\u{e9}llo \u{1F642}\",\"n\":[1,2,3]}";
$long = '{"k":"' . str_repeat('x', 5000) . "\u{1F642}" . '"}';

foreach (array('UTF-8' => 'UTF-8', 'char' => SQLSRV_ENC_CHAR) as $label => $charset) {
    $conn = connect(array('CharacterSet' => $charset));
    $table = 'sqlsrv_json_native_send';
    dropTable($conn, $table);
    sqlsrv_query($conn, "CREATE TABLE $table (id int, j json)") or die(print_r(sqlsrv_errors(), true));

    $ascii = '{"a":1,"b":"text"}';
    $text = ($charset === 'UTF-8') ? $doc : $ascii;
    $cases = array(
        1 => array($text, SQLSRV_SQLTYPE_JSON),
        2 => array($text, SQLSRV_SQLTYPE_JSON('max')),
        3 => array($text, SQLSRV_SQLTYPE_JSON(100)),
        4 => array($charset === 'UTF-8' ? $long : $ascii, SQLSRV_SQLTYPE_JSON(10)),
        5 => array(null, SQLSRV_SQLTYPE_JSON),
    );
    foreach ($cases as $id => $case) {
        $params = array($id, array($case[0], SQLSRV_PARAM_IN, null, $case[1]));
        $stmt = sqlsrv_query($conn, "INSERT INTO $table VALUES (?, ?)", $params);
        echo "$label insert $id: ", $stmt === false ? lastError() : 'ok', "\n";
    }

    // a prepared statement re-executes with new values
    $id = 0;
    $value = '';
    $stmt = sqlsrv_prepare($conn, "INSERT INTO $table VALUES (?, ?)",
                           array(&$id, array(&$value, SQLSRV_PARAM_IN, null, SQLSRV_SQLTYPE_JSON)));
    foreach (array(6 => '[1,2]', 7 => '{"x":null}') as $id => $value) {
        echo "$label prepared $id: ", sqlsrv_execute($stmt) ? 'ok' : lastError(), "\n";
    }
    sqlsrv_free_stmt($stmt);

    // a PHP stream is sent in chunks
    $stream = fopen('data://text/plain,' . rawurlencode('{"stream":true}'), 'r');
    $stmt = sqlsrv_query($conn, "INSERT INTO $table VALUES (8, ?)",
                         array(array($stream, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_STREAM(SQLSRV_ENC_CHAR), SQLSRV_SQLTYPE_JSON)));
    echo "$label stream: ", $stmt === false ? lastError() : 'ok', "\n";

    // the server validates json text and the connection stays usable
    $stmt = sqlsrv_query($conn, "INSERT INTO $table VALUES (9, ?)",
                         array(array('{not json', SQLSRV_PARAM_IN, null, SQLSRV_SQLTYPE_JSON)));
    echo "$label invalid json: ", $stmt === false ? 'rejected' : 'ACCEPTED', "\n";

    $expected = array(1 => $text, 2 => $text, 3 => $text, 4 => $cases[4][0], 5 => null,
                      6 => '[1,2]', 7 => '{"x":null}', 8 => '{"stream":true}');
    $stmt = sqlsrv_query($conn, "SELECT id, CAST(j AS nvarchar(max)) FROM $table ORDER BY id");
    $results = array();
    while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_NUMERIC)) {
        if ($row[1] === null || $expected[$row[0]] === null) {
            $same = $row[1] === $expected[$row[0]];
        } else {
            $same = json_decode($row[1], true) === json_decode($expected[$row[0]], true);
        }
        $results[] = $row[0] . ($same ? ' ok' : ' MISMATCH');
    }
    sqlsrv_free_stmt($stmt);
    echo "$label stored: ", implode(', ', $results), "\n";

    dropTable($conn, $table);
    sqlsrv_close($conn);
}
?>
--EXPECT--
UTF-8 insert 1: ok
UTF-8 insert 2: ok
UTF-8 insert 3: ok
UTF-8 insert 4: ok
UTF-8 insert 5: ok
UTF-8 prepared 6: ok
UTF-8 prepared 7: ok
UTF-8 stream: ok
UTF-8 invalid json: rejected
UTF-8 stored: 1 ok, 2 ok, 3 ok, 4 ok, 5 ok, 6 ok, 7 ok, 8 ok
char insert 1: ok
char insert 2: ok
char insert 3: ok
char insert 4: ok
char insert 5: ok
char prepared 6: ok
char prepared 7: ok
char stream: ok
char invalid json: rejected
char stored: 1 ok, 2 ok, 3 ok, 4 ok, 5 ok, 6 ok, 7 ok, 8 ok
