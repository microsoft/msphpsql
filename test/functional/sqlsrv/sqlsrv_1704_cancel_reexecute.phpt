--TEST--
Partially sent TVPs restart from the first row after cancellation with MARS on and off
--SKIPIF--
<?php require('skipif.inc'); ?>
--FILE--
<?php
require_once('MsCommon.inc');

function demand($condition, $message) {
    if (!$condition) {
        throw new RuntimeException($message . "\n" . print_r(sqlsrv_errors(), true));
    }
}
function query($conn, $sql) {
    $stmt = sqlsrv_query($conn, $sql);
    demand($stmt !== false, $sql);
    sqlsrv_free_stmt($stmt);
}
function memoryStream($value) {
    $stream = fopen('php://memory', 'w+');
    fwrite($stream, $value);
    rewind($stream);
    return $stream;
}
function finishSending($stmt) {
    for ($calls = 0; $calls < 32; $calls++) {
        $more = sqlsrv_send_stream_data($stmt);
        demand($more !== false, 'Sending failed');
        if ($more === null) {
            return;
        }
    }
    throw new RuntimeException('Sending exceeded the test-only call bound');
}

foreach ([false, true] as $mars) {
    $conn = connect(['MultipleActiveResultSets' => $mars]);
    $ids = 'srv_1704_cancel_ids';
    $text = 'srv_1704_cancel_text';
    foreach ([$ids, $text] as $type) {
        query($conn, "IF TYPE_ID('$type') IS NOT NULL DROP TYPE [$type]");
    }
    query($conn, "CREATE TYPE $ids AS TABLE(id int)");
    query($conn, "CREATE TYPE $text AS TABLE(id int, label varchar(32) NULL)");
    try {
        foreach ([false, true] as $mixed) {
            $type = $mixed ? $text : $ids;
            $tvp = [$type => $mixed ? [[1, 'old'], [2, null], [3, 'last']] : [[1], [2], [3]]];
            $neighbor = -1;
            $stream = memoryStream(str_repeat('old-', 6000));
            $params = [[&$tvp]];
            if ($mixed) {
                $params[] = [&$stream, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_STREAM(SQLSRV_ENC_CHAR),
                    SQLSRV_SQLTYPE_VARCHAR('max')];
            }
            $params[] = [&$neighbor];
            $sql = 'WITH input_rows AS (SELECT * FROM ?) SELECT id, ' .
                ($mixed ? 'label, CAST(? AS varchar(max)) AS payload, ' : '') .
                'CAST(? AS int) AS neighbor FROM input_rows ORDER BY id';
            $stmt = sqlsrv_prepare($conn, $sql, $params, ['SendStreamParamsAtExec' => false]);
            demand($stmt !== false, 'Prepare');
            foreach ([0, 1, 2] as $cancelAfter) {
                $tvp = [$type => $mixed ? [[1, 'old'], [2, null], [3, 'last']] : [[1], [2], [3]]];
                $neighbor = -1;
                fclose($stream);
                $stream = memoryStream(str_repeat('old-', 6000));
                demand(sqlsrv_execute($stmt), 'Initial execute');
                for ($sent = 0; $sent < $cancelAfter; $sent++) {
                    demand(sqlsrv_send_stream_data($stmt) === true, 'Expected a partial upload');
                }
                demand(sqlsrv_cancel($stmt), 'Cancel partial upload');

                $tvp = [$type => $mixed ? [[21, null], [24, 'new']] : [[21], [24]]];
                $neighbor = 17 + $cancelAfter;
                $payload = str_repeat("new-$cancelAfter-", 4000);
                fclose($stream);
                $stream = memoryStream($payload);
                demand(sqlsrv_execute($stmt), 'Re-execute after cancel');
                finishSending($stmt);
                $rows = [];
                while (($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) !== null) {
                    demand($row !== false, 'Fetch');
                    $rows[] = $row;
                }
                $expected = $mixed ?
                    [['id' => 21, 'label' => null, 'payload' => $payload, 'neighbor' => $neighbor],
                        ['id' => 24, 'label' => 'new', 'payload' => $payload, 'neighbor' => $neighbor]] :
                    [['id' => 21, 'neighbor' => $neighbor], ['id' => 24, 'neighbor' => $neighbor]];
                demand($rows === $expected, "Fresh rows with MARS=$mars, mixed=$mixed, cancelAfter=$cancelAfter");
            }
            sqlsrv_free_stmt($stmt);
            fclose($stream);
        }
    } finally {
        if (isset($stmt) && is_resource($stmt)) {
            sqlsrv_free_stmt($stmt);
        }
        if (isset($stream) && is_resource($stream)) {
            fclose($stream);
        }
        foreach ([$ids, $text] as $type) {
            query($conn, "DROP TYPE [$type]");
        }
        sqlsrv_close($conn);
    }
}
echo "Cancellation and repeated TVP execution succeeded\n";
?>
--EXPECT--
Cancellation and repeated TVP execution succeeded
