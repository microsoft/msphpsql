--TEST--
Manual and automatic sending preserve empty, multi-packet and mixed TVP stream parameters
--ENV--
PHPT_EXEC=true
--SKIPIF--
<?php require('skipif.inc'); ?>
--FILE--
<?php
require_once('MsCommon.inc');

function verify1704($condition)
{
    if (!$condition) {
        throw new RuntimeException(print_r(sqlsrv_errors(), true) ?: 'Unexpected result');
    }
}

function send1704($stmt)
{
    for ($i = 0; $i < 100; ++$i) {
        $more = sqlsrv_send_stream_data($stmt);
        if ($more !== true) {
            return $more;
        }
    }
    sqlsrv_cancel($stmt);
    throw new RuntimeException('Manual sending did not terminate');
}

$conn = connect(['CharacterSet' => 'UTF-8']);
$type = 'srv_1704_stream_ids';
$proc = 'srv_1704_stream_count';
dropProc($conn, $proc);
$stmt = sqlsrv_query($conn, dropTableTypeSQL($conn, $type));
verify1704($stmt !== false);
sqlsrv_free_stmt($stmt);
foreach ([
    "CREATE TYPE $type AS TABLE(id int)",
    "CREATE PROCEDURE $proc @A $type READONLY, @B varbinary(max), @C $type READONLY, @N int OUTPUT AS
        SET NOCOUNT ON; SET @N = (SELECT COUNT(*) FROM @A) + (SELECT COUNT(*) FROM @C);
        SELECT @B AS payload, @N AS n",
] as $sql) {
    $stmt = sqlsrv_query($conn, $sql);
    verify1704($stmt !== false);
    sqlsrv_free_stmt($stmt);
}

foreach ([true, false] as $atExec) {
    foreach (['', str_repeat("ab\0\xff", 5000)] as $payload) {
        $text = str_repeat("a\xc3\xa9\xe6\xbc\xa2", 4000);
        $binaryStream = fopen('php://temp', 'w+b');
        $textStream = fopen('php://temp', 'w+b');
        fwrite($binaryStream, $payload);
        fwrite($textStream, $text);
        rewind($binaryStream);
        rewind($textStream);
        $params = [
            [&$binaryStream, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_STREAM(SQLSRV_ENC_BINARY), SQLSRV_SQLTYPE_VARBINARY('max')],
            [&$textStream, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_STREAM('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR('max')],
        ];
        $stmt = sqlsrv_prepare($conn, 'SELECT CAST(? AS varbinary(max)), CAST(? AS nvarchar(max))',
            $params, ['SendStreamParamsAtExec' => $atExec]);
        verify1704($stmt !== false);
        for ($run = 0; $run < 2; ++$run) {
            verify1704(sqlsrv_execute($stmt));
            verify1704(send1704($stmt) === null);
            verify1704(sqlsrv_fetch_array($stmt, SQLSRV_FETCH_NUMERIC) === [$payload, $text]);
            verify1704(sqlsrv_next_result($stmt) === null);
        }
        sqlsrv_free_stmt($stmt);
        fclose($binaryStream);
        fclose($textStream);
    }
}
echo "Ordinary streams passed\n";

foreach ([true, false] as $atExec) {
    $payload = str_repeat("binary\0", 4000);
    $stream = fopen('php://temp', 'w+b');
    fwrite($stream, $payload);
    rewind($stream);
    $output = 0;
    $stmt = sqlsrv_query($conn, "{CALL $proc(?,?,?,?)}", [
        [[$type => [[1], [2]]], SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_TABLE, SQLSRV_SQLTYPE_TABLE],
        [$stream, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_STREAM(SQLSRV_ENC_BINARY), SQLSRV_SQLTYPE_VARBINARY('max')],
        [[$type => [[3]]], SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_TABLE, SQLSRV_SQLTYPE_TABLE],
        [&$output, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_INT, SQLSRV_SQLTYPE_INT],
    ], ['SendStreamParamsAtExec' => $atExec]);
    verify1704($stmt !== false);
    verify1704(send1704($stmt) === null);
    verify1704(sqlsrv_fetch_array($stmt, SQLSRV_FETCH_NUMERIC) === [$payload, 3]);
    verify1704(sqlsrv_next_result($stmt) === null && $output === 3);
    sqlsrv_free_stmt($stmt);
    fclose($stream);
}
echo "TVP and ordinary stream interleaving passed\n";

$stream = fopen('php://temp', 'w+b');
fwrite($stream, "\xff");
rewind($stream);
$stmt = sqlsrv_prepare($conn, 'SELECT CAST(? AS nvarchar(max))',
    [[$stream, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_STREAM('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR('max')]],
    ['SendStreamParamsAtExec' => false]);
verify1704($stmt !== false && sqlsrv_execute($stmt));
verify1704(send1704($stmt) === false);
verify1704(sqlsrv_errors(SQLSRV_ERR_ERRORS) !== null);
sqlsrv_free_stmt($stmt);
fclose($stream);
$stmt = sqlsrv_query($conn, 'SELECT 1');
verify1704($stmt !== false && sqlsrv_fetch_array($stmt, SQLSRV_FETCH_NUMERIC) === [1]);
sqlsrv_free_stmt($stmt);
echo "Stream error recovery passed\n";

dropProc($conn, $proc);
$stmt = sqlsrv_query($conn, dropTableTypeSQL($conn, $type));
verify1704($stmt !== false);
sqlsrv_free_stmt($stmt);
sqlsrv_close($conn);
?>
--EXPECT--
Ordinary streams passed
TVP and ordinary stream interleaving passed
Stream error recovery passed
