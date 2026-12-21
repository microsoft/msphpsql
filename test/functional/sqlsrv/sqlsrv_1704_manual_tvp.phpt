--TEST--
Manual TVP sending completes for integer rows, procedures, direct queries, and mixed streams
--SKIPIF--
<?php require('skipif.inc'); ?>
--FILE--
<?php
require_once('MsCommon.inc');

function checkedQuery($conn, $sql, $params = [], $options = []) {
    $stmt = sqlsrv_query($conn, $sql, $params, $options);
    if (!$stmt) {
        throw new RuntimeException(print_r(sqlsrv_errors(), true));
    }
    return $stmt;
}
function finishSending($stmt) {
    for ($calls = 0; $calls < 32; $calls++) {
        $more = sqlsrv_send_stream_data($stmt);
        if ($more === false) {
            throw new RuntimeException(print_r(sqlsrv_errors(), true));
        }
        if ($more === null) {
            if (sqlsrv_send_stream_data($stmt) !== null || sqlsrv_errors() !== null) {
                throw new RuntimeException('Completed sending was not stable');
            }
            return;
        }
    }
    throw new RuntimeException('Manual TVP sending exceeded the test-only call bound');
}
function rows($stmt) {
    $result = [];
    while (($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) !== null) {
        if ($row === false) {
            throw new RuntimeException(print_r(sqlsrv_errors(), true));
        }
        $result[] = $row;
    }
    return $result;
}

$conn = connect();
$ids = 'srv_1704_manual_ids';
$text = 'srv_1704_manual_text';
$proc = 'srv_1704_manual_proc';
$outputProc = 'srv_1704_manual_output';
$scalarProc = 'srv_1704_manual_scalar_output';
foreach ([$proc, $outputProc, $scalarProc] as $name) {
    dropProc($conn, $name);
}
foreach ([$ids, $text] as $type) {
    sqlsrv_free_stmt(checkedQuery($conn, "IF TYPE_ID('$type') IS NOT NULL DROP TYPE [$type]"));
}
sqlsrv_free_stmt(checkedQuery($conn, "CREATE TYPE $ids AS TABLE(id int)"));
sqlsrv_free_stmt(checkedQuery($conn, "CREATE TYPE $text AS TABLE(id int, label varchar(32) NULL)"));
sqlsrv_free_stmt(checkedQuery($conn, "CREATE PROC $proc @rows $ids READONLY AS
    BEGIN SET NOCOUNT ON; SELECT id FROM @rows ORDER BY id; END"));
sqlsrv_free_stmt(checkedQuery($conn, "CREATE PROC $outputProc @rows $ids READONLY, @total int OUTPUT AS
    BEGIN SET NOCOUNT ON; SELECT @total = SUM(id) FROM @rows; END"));
sqlsrv_free_stmt(checkedQuery($conn, "CREATE PROC $scalarProc @total int OUTPUT AS
    BEGIN SET NOCOUNT ON; SET @total = 25; END"));
try {
    $tvp = [$ids => [[7], [9]]];
    foreach ([false, true] as $automatic) {
        foreach (['procedure', 'query', 'prepared', 'count'] as $mode) {
            $sql = $mode === 'procedure' ? "{CALL $proc(?)}" :
                ($mode === 'count' ? 'SELECT COUNT(*) AS n, SUM(id) AS total FROM ?' :
                    'SELECT id FROM ? ORDER BY id');
            $options = ['SendStreamParamsAtExec' => $automatic];
            if ($mode === 'prepared') {
                $stmt = sqlsrv_prepare($conn, $sql, [[$tvp]], $options);
                if (!$stmt || !sqlsrv_execute($stmt)) {
                    throw new RuntimeException(print_r(sqlsrv_errors(), true));
                }
            } else {
                $stmt = checkedQuery($conn, $sql, [[$tvp]], $options);
            }
            finishSending($stmt);
            $expected = $mode === 'count' ? [['n' => 2, 'total' => 16]] : [['id' => 7], ['id' => 9]];
            var_dump(rows($stmt) === $expected);
            sqlsrv_free_stmt($stmt);
        }
    }
    $stmt = sqlsrv_prepare($conn, 'SELECT id FROM ? ORDER BY id', [[$tvp]], ['SendStreamParamsAtExec' => false]);
    if (sqlsrv_send_stream_data($stmt) !== false || sqlsrv_errors() === null) {
        throw new RuntimeException('Sending before execute must return false with a diagnostic');
    }
    if (!sqlsrv_execute($stmt)) {
        throw new RuntimeException(print_r(sqlsrv_errors(), true));
    }
    if (sqlsrv_send_stream_data($stmt) === false) {
        throw new RuntimeException(print_r(sqlsrv_errors(), true));
    }
    sqlsrv_cancel($stmt);
    if (sqlsrv_send_stream_data($stmt) !== false || sqlsrv_errors() === null) {
        throw new RuntimeException('Sending after cancel must return false with a diagnostic');
    }
    if (!sqlsrv_execute($stmt)) {
        throw new RuntimeException(print_r(sqlsrv_errors(), true));
    }
    finishSending($stmt);
    var_dump(rows($stmt) === [['id' => 7], ['id' => 9]]);
    sqlsrv_free_stmt($stmt);

    $stmt = checkedQuery($conn, 'SELECT id, label FROM ? ORDER BY id',
        [[[$text => [[3, 'alpha'], [8, null]]]]], ['SendStreamParamsAtExec' => false]);
    finishSending($stmt);
    var_dump(rows($stmt) === [['id' => 3, 'label' => 'alpha'], ['id' => 8, 'label' => null]]);
    sqlsrv_free_stmt($stmt);

    $payload = str_repeat('stream1704-', 2000);
    $stream = fopen('php://memory', 'w+');
    fwrite($stream, $payload);
    rewind($stream);
    $stmt = checkedQuery($conn,
        'SELECT id, CAST(? AS varchar(max)) AS payload, CAST(? AS int) AS neighbor FROM ? ORDER BY id',
        [[$stream, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_STREAM(SQLSRV_ENC_CHAR), SQLSRV_SQLTYPE_VARCHAR('max')],
            17, [$tvp]], ['SendStreamParamsAtExec' => false]);
    finishSending($stmt);
    var_dump(rows($stmt) === [['id' => 7, 'payload' => $payload, 'neighbor' => 17],
        ['id' => 9, 'payload' => $payload, 'neighbor' => 17]]);
    sqlsrv_free_stmt($stmt);
    fclose($stream);

    $total = -1;
    $stmt = checkedQuery($conn, "{CALL $outputProc(?, ?)}", [[$tvp],
        [&$total, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_INT, SQLSRV_SQLTYPE_INT]],
        ['SendStreamParamsAtExec' => false]);
    finishSending($stmt);
    var_dump($total === 16);
    sqlsrv_free_stmt($stmt);

    $total = -1;
    $stmt = checkedQuery($conn, "{CALL $scalarProc(?)}",
        [[&$total, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_INT, SQLSRV_SQLTYPE_INT]],
        ['SendStreamParamsAtExec' => false]);
    finishSending($stmt);
    var_dump($total === 25);
    // A delivered output must not be written again when the statement is drained afterwards.
    $total = 99;
    while (sqlsrv_next_result($stmt)) {
    }
    var_dump($total === 99);
    sqlsrv_free_stmt($stmt);
} finally {
    if (isset($stmt) && is_resource($stmt)) {
        sqlsrv_free_stmt($stmt);
    }
    foreach ([$proc, $outputProc, $scalarProc] as $name) {
        dropProc($conn, $name);
    }
    foreach ([$ids, $text] as $type) {
        sqlsrv_free_stmt(checkedQuery($conn, "DROP TYPE [$type]"));
    }
    sqlsrv_close($conn);
}
?>
--EXPECT--
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
