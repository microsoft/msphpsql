--TEST--
Output truncation found after a rowset keeps the first output converted and the partial second output
--SKIPIF--
<?php require('skipif.inc'); ?>
--FILE--
<?php
require_once('MsCommon.inc');

$conn = connect();
$proc = 'srv_1704_output_partial_rowset';
dropProc($conn, $proc);
$sql = "CREATE PROCEDURE $proc @first nvarchar(16) OUTPUT, @second nvarchar(16) OUTPUT
    AS BEGIN SET NOCOUNT ON; SELECT 1 AS one; SET @first = N'hello'; SET @second = N'far too long for four'; END";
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
var_dump($stmt !== false);
var_dump(sqlsrv_fetch($stmt));
var_dump(sqlsrv_next_result($stmt));
var_dump($first);
// The raw partial write of the unconverted output is kept, as before native output buffers were used.
var_dump(strncmp($second, "f\0a\0", 4) === 0);
echo strpos(sqlsrv_errors()[0]['message'], 'right truncated') !== false ? "truncation reported\n" : "unexpected error\n";

dropProc($conn, $proc);
sqlsrv_close($conn);
echo "Done\n";
?>
--EXPECT--
bool(true)
bool(true)
bool(false)
string(5) "hello"
bool(true)
truncation reported
Done
