--TEST--
PDO LOB data remains readable after statement cleanup
--SKIPIF--
<?php require('skipif.inc'); ?>
--FILE--
<?php
require_once('MsCommon.inc');

$conn = connect();
foreach (array('varchar(max)', 'nvarchar(max)', 'varbinary(max)') as $type) {
    $stmt = $conn->prepare("SELECT CONVERT($type, REPLICATE(CAST('x' AS varchar(max)), 200000))");
    $stmt->execute();
    $stmt->bindColumn(1, $lob, PDO::PARAM_LOB);
    if (!$stmt->fetch(PDO::FETCH_BOUND)) {
        die('Could not fetch LOB.');
    }
    unset($stmt);
    $data = is_resource($lob) ? stream_get_contents($lob) : $lob;
    if ($data !== str_repeat('x', 200000)) {
        die('LOB data changed after statement cleanup.');
    }
    if (is_resource($lob)) {
        fclose($lob);
    }
    unset($lob);
    $stmt = $conn->query('SELECT 1');
    if ($stmt->fetchColumn() != 1) {
        die('Connection reuse failed.');
    }
    unset($stmt);
    echo "$type: passed\n";
}
?>
--EXPECT--
varchar(max): passed
nvarchar(max): passed
varbinary(max): passed
