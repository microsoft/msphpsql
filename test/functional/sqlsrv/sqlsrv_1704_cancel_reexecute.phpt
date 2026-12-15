--TEST--
Manual TVP and stream uploads can be cancelled and re-executed with MARS on or off
--ENV--
PHPT_EXEC=true
--SKIPIF--
<?php require('skipif.inc'); ?>
--FILE--
<?php
require_once('MsCommon.inc');

function check1704($condition, $message = 'Unexpected result')
{
    if (!$condition) {
        throw new RuntimeException(print_r(sqlsrv_errors(), true) ?: $message);
    }
}

function finish1704($stmt)
{
    for ($i = 0; $i < 100; ++$i) {
        $more = sqlsrv_send_stream_data($stmt);
        if ($more !== true) {
            check1704($more === null);
            return;
        }
    }
    sqlsrv_cancel($stmt);
    throw new RuntimeException('Manual sending did not terminate');
}

foreach ([false, true] as $mars) {
    $conn = connect(['MultipleActiveResultSets' => $mars]);
    $type = 'srv_1704_cancel_ids';
    $stmt = sqlsrv_query($conn, dropTableTypeSQL($conn, $type));
    check1704($stmt !== false);
    sqlsrv_free_stmt($stmt);
    $stmt = sqlsrv_query($conn, "CREATE TYPE $type AS TABLE(id int)");
    check1704($stmt !== false);
    sqlsrv_free_stmt($stmt);

    $tvp = [$type => [[1], [2]]];
    $stmt = sqlsrv_prepare($conn, 'SELECT COUNT(*) FROM ?',
        [[&$tvp, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_TABLE, SQLSRV_SQLTYPE_TABLE]],
        ['SendStreamParamsAtExec' => false]);
    check1704($stmt !== false);
    check1704(sqlsrv_send_stream_data($stmt) === false);
    for ($packets = 0; $packets < 2; ++$packets) {
        check1704(sqlsrv_execute($stmt));
        if ($packets) {
            check1704(sqlsrv_send_stream_data($stmt) === true);
        }
        check1704(sqlsrv_cancel($stmt));
        check1704(sqlsrv_send_stream_data($stmt) === false);
        $tvp = [$type => [[3], [4], [5]]];
        check1704(sqlsrv_execute($stmt));
        finish1704($stmt);
        $row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_NUMERIC);
        check1704($row === [3], 'Unexpected row after cancellation: ' . var_export($row, true));
        check1704(sqlsrv_next_result($stmt) === null);
        check1704(sqlsrv_send_stream_data($stmt) === null);
    }
    sqlsrv_free_stmt($stmt);

    $payload = str_repeat("value\0\xff", 5000);
    $stream = fopen('php://temp', 'w+b');
    fwrite($stream, $payload);
    rewind($stream);
    $stmt = sqlsrv_prepare($conn, 'SELECT CAST(? AS varbinary(max))',
        [[&$stream, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_STREAM(SQLSRV_ENC_BINARY), SQLSRV_SQLTYPE_VARBINARY('max')]],
        ['SendStreamParamsAtExec' => false]);
    check1704($stmt !== false && sqlsrv_execute($stmt));
    check1704(sqlsrv_send_stream_data($stmt) === true);
    check1704(sqlsrv_cancel($stmt));
    check1704(sqlsrv_send_stream_data($stmt) === false);
    rewind($stream);
    check1704(sqlsrv_execute($stmt));
    finish1704($stmt);
    check1704(sqlsrv_fetch_array($stmt, SQLSRV_FETCH_NUMERIC) === [$payload]);
    check1704(sqlsrv_next_result($stmt) === null);
    sqlsrv_free_stmt($stmt);
    fclose($stream);

    $stmt = sqlsrv_query($conn, 'SELECT 1');
    check1704($stmt !== false && sqlsrv_fetch_array($stmt, SQLSRV_FETCH_NUMERIC) === [1]);
    sqlsrv_free_stmt($stmt);
    $stmt = sqlsrv_query($conn, dropTableTypeSQL($conn, $type));
    check1704($stmt !== false);
    sqlsrv_free_stmt($stmt);
    sqlsrv_close($conn);
    echo 'Cancellation and rebinding passed with MARS ', ($mars ? 'on' : 'off'), "\n";
}
?>
--EXPECT--
Cancellation and rebinding passed with MARS off
Cancellation and rebinding passed with MARS on
