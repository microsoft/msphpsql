--TEST--
PDO_SQLSRV reports a JSON output parameter buffer exceeding PHP memory_limit before executing
--SKIPIF--
<?php
if (PHP_INT_SIZE !== 8) {
    die("skip large json capacities require a 64-bit build");
}
require('skipif.inc');
?>
--INI--
memory_limit=256M
--FILE--
<?php
require_once('MsCommon_mid-refactor.inc');

$conn = connect('', array(), PDO::ERRMODE_EXCEPTION, true);
$stmt = $conn->prepare('SELECT ?');
$json = array(PDO::SQLSRV_PARAM_DECLARED_STR_TYPE => PDO::SQLSRV_PARAM_DECLARED_STR_TYPE_JSON,
    PDO::SQLSRV_PARAM_DECLARED_STR_LENGTH => PDO::SQLSRV_PARAM_DECLARED_STR_LENGTH_MAX);
$value = 'old';
$stmt->bindParam(1, $value, PDO::PARAM_STR, 1073741822, $json);
try {
    $stmt->execute();
    echo "Unexpected execution\n";
} catch (PDOException $e) {
    echo implode(' ', $e->errorInfo), "\n";
}
echo "$value\n";
$stmt->bindValue(1, 'reused');
$stmt->execute();
echo $stmt->fetchColumn(), "\n";
?>
--EXPECT--
IMSSP -119 Memory for the buffer of parameter 1 could not be allocated.
old
reused
