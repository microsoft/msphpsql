--TEST--
A later output truncation error does not corrupt an earlier UTF-8 output that was already converted
--SKIPIF--
<?php require('skipif.inc'); ?>
--FILE--
<?php
require_once('MsCommon.inc');

$conn = connect();
$proc = 'srv_1704_output_partial';
dropProc($conn, $proc);
$sql = "CREATE PROCEDURE $proc @first nvarchar(16) OUTPUT, @second nvarchar(16) OUTPUT
    AS BEGIN SET NOCOUNT ON; SET @first = N'hello'; SET @second = N'far too long for four'; END";
if (!sqlsrv_query($conn, $sql)) {
    die(print_r(sqlsrv_errors(), true));
}

$first = '';
$second = '';
sqlsrv_configure('WarningsReturnAsErrors', 0);
$stmt = sqlsrv_query($conn, "{CALL $proc (?, ?)}", [
    [&$first, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR(16)],
    [&$second, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR(4)],
]);
var_dump($stmt);
var_dump($first);
echo strpos(sqlsrv_errors()[0]['message'], 'right truncated') !== false ? "truncation reported\n" : "unexpected error\n";

dropProc($conn, $proc);
sqlsrv_close($conn);
echo "Done\n";
?>
--EXPECT--
bool(false)
string(5) "hello"
truncation reported
Done
