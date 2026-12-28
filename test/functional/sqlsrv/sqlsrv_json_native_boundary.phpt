--TEST--
SQLSRV native json fetch preserves supplementary characters at SQLGetData chunk boundaries
--DESCRIPTION--
Runs only when the ODBC driver describes json columns as the native json type.
The UTF-16 chunk boundaries for both forward-only and client-buffered string fetches
fall at 1024, 2048 and 4096 code units; a surrogate pair is placed so that its high
surrogate is the last unit of a chunk, and at neighbouring offsets.
--SKIPIF--
<?php $jsonRequirement = 'native'; require('skipif_json.inc'); ?>
--FILE--
<?php
require_once('MsCommon.inc');

$conn = connect(array('CharacterSet' => 'UTF-8'));
$table = 'sqlsrv_json_native_boundary';
dropTable($conn, $table);
sqlsrv_query($conn, "CREATE TABLE $table (id int, j json)") or die(print_r(sqlsrv_errors(), true));

// '{"k":"' is 6 UTF-16 units, so the emoji starts at unit $offset
$offsets = array(1022, 1023, 1024, 2047, 4095);
$expected = array();
foreach ($offsets as $offset) {
    $expected[$offset] = '{"k":"' . str_repeat('a', $offset - 6) . "\u{1F642}" . str_repeat('b', 3000) . '"}';
    $params = array($offset, array($expected[$offset], SQLSRV_PARAM_IN, null, SQLSRV_SQLTYPE_JSON));
    sqlsrv_query($conn, "INSERT INTO $table VALUES (?, ?)", $params) or die(print_r(sqlsrv_errors(), true));
}

$cursors = array('forward' => array(), 'buffered' => array('Scrollable' => SQLSRV_CURSOR_CLIENT_BUFFERED));
$columns = array('json' => 'j', 'nvarchar(max) control' => 'CAST(j AS nvarchar(max))');
foreach ($cursors as $mode => $options) {
    foreach ($columns as $label => $expression) {
        $stmt = sqlsrv_query($conn, "SELECT id, $expression FROM $table ORDER BY id", array(), $options);
        $results = array();
        while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_NUMERIC)) {
            $same = hash('sha256', $row[1]) === hash('sha256', $expected[$row[0]]);
            $results[] = $row[0] . ($same ? ' ok' : ' MISMATCH (' . strlen($row[1]) . ' bytes)');
        }
        sqlsrv_free_stmt($stmt);
        echo "$mode $label: ", implode(', ', $results), "\n";
    }
}

dropTable($conn, $table);
sqlsrv_close($conn);
?>
--EXPECT--
forward json: 1022 ok, 1023 ok, 1024 ok, 2047 ok, 4095 ok
forward nvarchar(max) control: 1022 ok, 1023 ok, 1024 ok, 2047 ok, 4095 ok
buffered json: 1022 ok, 1023 ok, 1024 ok, 2047 ok, 4095 ok
buffered nvarchar(max) control: 1022 ok, 1023 ok, 1024 ok, 2047 ok, 4095 ok
