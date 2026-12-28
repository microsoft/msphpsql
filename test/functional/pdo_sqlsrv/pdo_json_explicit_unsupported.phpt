--TEST--
PDO_SQLSRV declared json parameters fail without a text fallback when the ODBC driver lacks the json type
--DESCRIPTION--
Runs only when the server supports json but the ODBC driver describes it as a
character type. A json declaration must report the driver error and must not be
retried as text.
--SKIPIF--
<?php $jsonRequirement = 'text'; require('skipif_json.inc'); ?>
--FILE--
<?php
require_once('MsCommon_mid-refactor.inc');

$conn = connect('', array(), PDO::ERRMODE_EXCEPTION, true);
$table = 'pdo_json_explicit_unsupported';
dropTable($conn, $table);
$conn->exec("CREATE TABLE $table (id int, j json)");

$json = array(PDO::SQLSRV_PARAM_DECLARED_STR_TYPE => PDO::SQLSRV_PARAM_DECLARED_STR_TYPE_JSON,
              PDO::SQLSRV_PARAM_DECLARED_STR_LENGTH => PDO::SQLSRV_PARAM_DECLARED_STR_LENGTH_MAX);
$value = '{"a":1}';

$stmt = $conn->prepare("INSERT INTO $table VALUES (1, ?)");
$stmt->bindParam(1, $value, PDO::PARAM_STR, 0, $json);
try {
    $stmt->execute();
    echo "binding declaration: ACCEPTED\n";
} catch (PDOException $e) {
    echo "binding declaration: ", $e->errorInfo[0], "\n";
}

$stmt = $conn->prepare("INSERT INTO $table VALUES (2, ?)");
$stmt->setAttribute(PDO::SQLSRV_ATTR_PARAM_METADATA, array(1 => $json));
try {
    $stmt->execute(array($value));
    echo "statement declaration: ACCEPTED\n";
} catch (PDOException $e) {
    echo "statement declaration: ", $e->errorInfo[0], "\n";
}

echo "rows written: ", $conn->query("SELECT COUNT(*) FROM $table")->fetchColumn(), "\n";

// default PDO::PARAM_STR binding is unaffected
$stmt = $conn->prepare("INSERT INTO $table VALUES (3, ?)");
$stmt->execute(array($value));
echo "text binding: ok\n";

dropTable($conn, $table);
unset($stmt);
unset($conn);
?>
--EXPECT--
binding declaration: HY004
statement declaration: HY004
rows written: 0
text binding: ok
