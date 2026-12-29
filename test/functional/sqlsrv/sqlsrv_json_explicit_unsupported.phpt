--TEST--
SQLSRV explicit SQLSRV_SQLTYPE_JSON fails without a text fallback when the ODBC driver lacks the json type
--DESCRIPTION--
Runs only when the server supports json but the ODBC driver describes it as a
character type. An explicit json parameter must report the driver error and must
not be retried as text.
--SKIPIF--
<?php $jsonRequirement = 'text'; require('skipif_json.inc'); ?>
--FILE--
<?php
require_once('MsCommon.inc');

function lastError()
{
    $errors = sqlsrv_errors();
    return $errors[0]['SQLSTATE'];
}

$conn = connect(array('CharacterSet' => 'UTF-8'));
$table = 'sqlsrv_json_explicit_unsupported';
dropTable($conn, $table);
sqlsrv_query($conn, "CREATE TABLE $table (id int, j json)") or die(print_r(sqlsrv_errors(), true));

$value = '{"a":1}';
$params = array(array($value, SQLSRV_PARAM_IN, null, SQLSRV_SQLTYPE_JSON));
$stmt = sqlsrv_query($conn, "INSERT INTO $table VALUES (1, ?)", $params);
echo "sqlsrv_query: ", $stmt === false ? lastError() : 'ACCEPTED', "\n";

$stmt = sqlsrv_prepare($conn, "INSERT INTO $table VALUES (2, ?)", $params);
echo "sqlsrv_execute: ", sqlsrv_execute($stmt) ? 'ACCEPTED' : lastError(), "\n";
sqlsrv_free_stmt($stmt);

$stmt = sqlsrv_query($conn, "INSERT INTO $table VALUES (4, ?)", array(array($value, SQLSRV_PARAM_IN, null, SQLSRV_SQLTYPE_JSON(100))));
echo "sized sqlsrv_query: ", $stmt === false ? lastError() : 'ACCEPTED', "\n";

$stmt = sqlsrv_query($conn, "SELECT COUNT(*) FROM $table");
sqlsrv_fetch($stmt);
echo "rows written: ", sqlsrv_get_field($stmt, 0), "\n";
sqlsrv_free_stmt($stmt);

// inferred text binding is unaffected
$stmt = sqlsrv_query($conn, "INSERT INTO $table VALUES (3, ?)", array($value));
echo "text binding: ", $stmt === false ? lastError() : 'ok', "\n";

dropTable($conn, $table);
sqlsrv_close($conn);
?>
--EXPECT--
sqlsrv_query: HY004
sqlsrv_execute: HY004
sized sqlsrv_query: HY004
rows written: 0
text binding: ok
