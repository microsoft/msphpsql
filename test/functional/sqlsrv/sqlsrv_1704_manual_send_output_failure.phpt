--TEST--
Manual stream send keeps finalized and unfinished outputs intact when an output truncation error occurs
--SKIPIF--
<?php require('skipif.inc'); ?>
--FILE--
<?php
require_once('MsCommon.inc');

class FreesOther {
    public function __destruct() {
        sqlsrv_free_stmt($GLOBALS['other']);
    }
}

$conn = connect();
$proc = 'srv_1704_manual_send_output';
dropProc($conn, $proc);
$sql = "CREATE PROCEDURE $proc @in nvarchar(max), @first nvarchar(16) OUTPUT, @second nvarchar(16) OUTPUT
    AS BEGIN SET NOCOUNT ON; SET @first = N'hello'; SET @second = N'far too long for four'; END";
if (!sqlsrv_query($conn, $sql)) {
    die(print_r(sqlsrv_errors(), true));
}

$data = fopen('php://memory', 'w+');
fwrite($data, str_repeat('x', 100));
rewind($data);
$first = '';
$second = '';
sqlsrv_configure('WarningsReturnAsErrors', 0);
$stmt = sqlsrv_prepare($conn, "{CALL $proc (?, ?, ?)}", [
    [&$data, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_STREAM(SQLSRV_ENC_CHAR), SQLSRV_SQLTYPE_NVARCHAR('max')],
    [&$first, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR(16)],
    [&$second, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR(4)],
], ['SendStreamParamsAtExec' => false]);
var_dump(sqlsrv_execute($stmt));
$other = sqlsrv_query($conn, 'SELECT 1');
$first = new FreesOther();
$result = true;
$sends = 0;
while ($result = sqlsrv_send_stream_data($stmt)) {
    if (++$sends > 100) {
        die("send loop did not terminate\n");
    }
}
var_dump($result);
var_dump($first);
var_dump(bin2hex($second));
$errors = sqlsrv_errors();
echo ($errors && strpos($errors[0]['message'], 'right truncated') !== false) ? "truncation reported\n" : "no truncation error\n";

dropProc($conn, $proc);
sqlsrv_close($conn);
echo "Done\n";
?>
--EXPECT--
bool(true)
bool(false)
string(5) "hello"
string(16) "6600610072002000"
truncation reported
Done
