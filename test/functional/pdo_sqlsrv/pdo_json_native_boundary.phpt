--TEST--
PDO_SQLSRV native json fetch preserves supplementary characters at SQLGetData chunk boundaries
--DESCRIPTION--
Runs only when the ODBC driver describes json columns as the native json type.
The UTF-16 chunk boundaries for both forward-only and buffered string fetches fall at
1024, 2048 and 4096 code units; a surrogate pair is placed so that its high surrogate
is the last unit of a chunk, and at neighbouring offsets.
--SKIPIF--
<?php $jsonRequirement = 'native'; require('skipif_json.inc'); ?>
--FILE--
<?php
require_once('MsCommon_mid-refactor.inc');

$conn = connect('', array(), PDO::ERRMODE_EXCEPTION, true);
$table = 'pdo_json_native_boundary';
dropTable($conn, $table);
$conn->exec("CREATE TABLE $table (id int, j json)");

$json = array(PDO::SQLSRV_PARAM_DECLARED_STR_TYPE => PDO::SQLSRV_PARAM_DECLARED_STR_TYPE_JSON,
              PDO::SQLSRV_PARAM_DECLARED_STR_LENGTH => PDO::SQLSRV_PARAM_DECLARED_STR_LENGTH_MAX);
$insert = $conn->prepare("INSERT INTO $table VALUES (?, ?)");
$insert->setAttribute(PDO::SQLSRV_ATTR_PARAM_METADATA, array(2 => $json));

// '{"k":"' is 6 UTF-16 units, so the emoji starts at unit $offset
$offsets = array(1022, 1023, 1024, 2047, 4095);
$expected = array();
foreach ($offsets as $offset) {
    $expected[$offset] = '{"k":"' . str_repeat('a', $offset - 6) . "\u{1F642}" . str_repeat('b', 3000) . '"}';
    $insert->execute(array($offset, $expected[$offset]));
}

$cursors = array('forward' => array(),
                 'buffered' => array(PDO::ATTR_CURSOR => PDO::CURSOR_SCROLL, PDO::SQLSRV_ATTR_CURSOR_SCROLL_TYPE => PDO::SQLSRV_CURSOR_BUFFERED));
$columns = array('json' => 'j', 'nvarchar(max) control' => 'CAST(j AS nvarchar(max))');
foreach ($cursors as $mode => $options) {
    foreach ($columns as $label => $expression) {
        $stmt = $conn->prepare("SELECT id, $expression FROM $table ORDER BY id", $options);
        $stmt->execute();
        $results = array();
        foreach ($stmt->fetchAll(PDO::FETCH_NUM) as $row) {
            $same = hash('sha256', $row[1]) === hash('sha256', $expected[$row[0]]);
            $results[] = $row[0] . ($same ? ' ok' : ' MISMATCH (' . strlen($row[1]) . ' bytes)');
        }
        echo "$mode $label: ", implode(', ', $results), "\n";
    }
}

dropTable($conn, $table);
unset($stmt);
unset($insert);
unset($conn);
?>
--EXPECT--
forward json: 1022 ok, 1023 ok, 1024 ok, 2047 ok, 4095 ok
forward nvarchar(max) control: 1022 ok, 1023 ok, 1024 ok, 2047 ok, 4095 ok
buffered json: 1022 ok, 1023 ok, 1024 ok, 2047 ok, 4095 ok
buffered nvarchar(max) control: 1022 ok, 1023 ok, 1024 ok, 2047 ok, 4095 ok
