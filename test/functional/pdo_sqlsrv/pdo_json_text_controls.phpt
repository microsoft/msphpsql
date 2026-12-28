--TEST--
PDO_SQLSRV json columns keep PDO::PARAM_STR binding, string fetch and nvarchar(max) projections with any ODBC driver
--DESCRIPTION--
Runs whenever the server supports the json type, whether or not the ODBC driver
reports the native type. Supplementary characters are placed at the UTF-16
SQLGetData chunk boundaries (1024, 2048 and 4096 units) of the CAST projection.
--SKIPIF--
<?php $jsonRequirement = 'server'; require('skipif_json.inc'); ?>
--FILE--
<?php
require_once('MsCommon_mid-refactor.inc');

$conn = connect('', array(), PDO::ERRMODE_EXCEPTION, true);
$table = 'pdo_json_text_controls';
dropTable($conn, $table);
$conn->exec("CREATE TABLE $table (id int, j json)");

$insert = $conn->prepare("INSERT INTO $table VALUES (?, ?)");
$offsets = array(1022, 1023, 1024, 2047, 4095);
$expected = array();
foreach ($offsets as $offset) {
    $expected[$offset] = '{"k":"' . str_repeat('a', $offset - 6) . "\u{1F642}" . str_repeat('b', 3000) . '"}';
    $insert->execute(array($offset, $expected[$offset]));
}
$short = "{\"name\":\"h\u{e9}llo \u{1F642}\"}";
$insert->execute(array(1, $short));
$insert->bindValue(1, 2, PDO::PARAM_INT);
$insert->bindValue(2, null, PDO::PARAM_NULL);
$insert->execute();

$cursors = array('forward' => array(),
                 'buffered' => array(PDO::ATTR_CURSOR => PDO::CURSOR_SCROLL, PDO::SQLSRV_ATTR_CURSOR_SCROLL_TYPE => PDO::SQLSRV_CURSOR_BUFFERED));
foreach ($cursors as $mode => $options) {
    $stmt = $conn->prepare("SELECT id, CAST(j AS nvarchar(max)) FROM $table WHERE id > 1000 ORDER BY id", $options);
    $stmt->execute();
    $results = array();
    foreach ($stmt->fetchAll(PDO::FETCH_NUM) as $row) {
        $same = hash('sha256', $row[1]) === hash('sha256', $expected[$row[0]]);
        $results[] = $row[0] . ($same ? ' ok' : ' MISMATCH');
    }
    echo "$mode nvarchar(max): ", implode(', ', $results), "\n";

    // a direct json column fetch is a PHP string (or NULL) away from chunk boundaries
    $stmt = $conn->prepare("SELECT id, j FROM $table WHERE id < 1000 ORDER BY id", $options);
    $stmt->execute();
    $results = array();
    foreach ($stmt->fetchAll(PDO::FETCH_NUM) as $row) {
        $results[] = $row[0] . ' ' . ($row[1] === null ? 'NULL' : ($row[1] === $short ? 'string ok' : 'MISMATCH'));
    }
    echo "$mode json: ", implode(', ', $results), "\n";
}

$stmt = $conn->query("SELECT (SELECT id, CAST(j AS nvarchar(max)) AS j FROM $table WHERE id = 1 FOR JSON PATH, WITHOUT_ARRAY_WRAPPER) AS f");
$meta = $stmt->getColumnMeta(0);
echo "FOR JSON: decl_type ", $meta['sqlsrv:decl_type'], ", ", $stmt->fetchColumn() === '{"id":1,"j":"' . str_replace('"', '\"', $short) . '"}' ? 'string ok' : 'MISMATCH', "\n";

dropTable($conn, $table);
unset($stmt);
unset($insert);
unset($conn);
?>
--EXPECT--
forward nvarchar(max): 1022 ok, 1023 ok, 1024 ok, 2047 ok, 4095 ok
forward json: 1 string ok, 2 NULL
buffered nvarchar(max): 1022 ok, 1023 ok, 1024 ok, 2047 ok, 4095 ok
buffered json: 1 string ok, 2 NULL
FOR JSON: decl_type nvarchar, string ok
