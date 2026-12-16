--TEST--
sqlsrv_num_fields reports an error instead of throwing when the statement was cancelled
--SKIPIF--
<?php require('skipif.inc'); ?>
--FILE--
<?php
require_once('MsCommon.inc');

$conn = connect();
$stmt = sqlsrv_query($conn, "SELECT 1 AS a, 2 AS b");
var_dump(sqlsrv_num_fields($stmt));

sqlsrv_cancel($stmt);
var_dump(sqlsrv_num_fields($stmt));
$errors = sqlsrv_errors();
echo is_array($errors) && count($errors) > 0 ? "error reported\n" : "no error\n";

sqlsrv_free_stmt($stmt);
sqlsrv_close($conn);
echo "Done\n";
?>
--EXPECT--
int(2)
bool(false)
error reported
Done
