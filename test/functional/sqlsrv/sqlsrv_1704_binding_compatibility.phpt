--TEST--
Owned ODBC bindings preserve repeated SQLSRV inputs, streams and output parameter conversions
--ENV--
PHPT_EXEC=true
--SKIPIF--
<?php require('skipif.inc'); ?>
--FILE--
<?php
require_once('MsCommon.inc');
function checkBindings1704($value, $message = 'Binding operation failed') {
    if (!$value) {
        throw new RuntimeException($message . print_r(sqlsrv_errors(), true));
    }
}
$conn = connect(['CharacterSet' => 'UTF-8']);
$proc = 'srv_1704_binding_compatibility';
checkBindings1704(sqlsrv_query($conn, dropProcSQL($conn, $proc)) !== false);
checkBindings1704(sqlsrv_query($conn, "CREATE PROCEDURE $proc
    @i int, @s nvarchar(32), @b varbinary(max),
    @oi int OUTPUT, @os nvarchar(32) OUTPUT, @ob varbinary(32) OUTPUT AS
    SET NOCOUNT ON;
    SELECT @i, @s, DATALENGTH(@b);
    SET @oi = @i + 1; SET @os = @s; SET @ob = SUBSTRING(@b, 1, 32)") !== false);
foreach ([true, false] as $automatic) {
    $i = 0;
    $text = '';
    $stream = null;
    $outInt = 0;
    $outText = '';
    $outBinary = '';
    $stmt = sqlsrv_prepare($conn, "{CALL $proc(?,?,?,?,?,?)}", [
        [&$i, SQLSRV_PARAM_IN],
        [&$text, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR(32)],
        [&$stream, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_STREAM(SQLSRV_ENC_BINARY), SQLSRV_SQLTYPE_VARBINARY('max')],
        [&$outInt, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_INT, SQLSRV_SQLTYPE_INT],
        [&$outText, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR(32)],
        [&$outBinary, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_STRING(SQLSRV_ENC_BINARY), SQLSRV_SQLTYPE_VARBINARY(32)]
    ], ['SendStreamParamsAtExec' => $automatic]);
    checkBindings1704($stmt !== false);
    foreach (['', "text\xc3\xa9", 'last'] as $i => $text) {
        $payload = str_repeat("binary\0\xff", $i * 2000);
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, $payload);
        rewind($stream);
        checkBindings1704(sqlsrv_execute($stmt));
        if (!$automatic) {
            for ($packets = 0; $packets < 100; ++$packets) {
                $more = sqlsrv_send_stream_data($stmt);
                if ($more !== true) {
                    break;
                }
            }
            checkBindings1704($more === null);
        }
        $row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_NUMERIC);
        checkBindings1704($row === [$i, $text, (string)strlen($payload)],
            var_export([$row, [$i, $text, (string)strlen($payload)]], true));
        checkBindings1704(sqlsrv_next_result($stmt) === null);
        checkBindings1704($outInt === $i + 1 && $outText === $text && $outBinary === substr($payload, 0, 32));
        fclose($stream);
    }
    sqlsrv_free_stmt($stmt);
}
checkBindings1704(sqlsrv_query($conn, "DROP PROCEDURE $proc") !== false);
sqlsrv_close($conn);
echo "SQLSRV binding compatibility preserved\n";
?>
--EXPECT--
SQLSRV binding compatibility preserved
