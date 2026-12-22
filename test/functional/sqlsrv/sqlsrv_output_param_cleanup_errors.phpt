--TEST--
SQLSRV destructor finalization reports conversion errors without interrupting cleanup
--SKIPIF--
<?php require('skipif.inc'); ?>
--FILE--
<?php
require_once('MsCommon.inc');

$conn = connect();
$proc = getTempProcName('output_cleanup_errors');
$stmt = sqlsrv_query($conn, "CREATE PROCEDURE $proc
    @s nvarchar(50) OUTPUT, @good nvarchar(50) OUTPUT AS
    SET NOCOUNT ON;
    SELECT 1 AS a; SELECT 2 AS b;
    SET @s = N'Too long'; SET @good = N'Final';");
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
sqlsrv_free_stmt($stmt);

foreach (['free', 'unwind', 'complete'] as $mode) {
    $out = $good = '';
    $stmt = sqlsrv_query($conn, "{CALL $proc(?, ?)}", [
        [&$out, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR(3)],
        [&$good, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR(50)],
    ]);
    if ($stmt === false) {
        die(print_r(sqlsrv_errors(), true));
    }
    if ($mode === 'complete') {
        while (($next = sqlsrv_next_result($stmt)) === true) {
        }
        if ($next !== false) {
            throw new Exception('Explicit completion did not report truncation');
        }
        sqlsrv_free_stmt($stmt);
    } elseif ($mode === 'free') {
        sqlsrv_free_stmt($stmt);
    } else {
        try {
            try {
                throw new RuntimeException('original');
            } finally {
                unset($stmt);
            }
        } catch (RuntimeException $e) {
            if ($e->getMessage() !== 'original') {
                throw $e;
            }
        }
    }
    $errors = sqlsrv_errors(SQLSRV_ERR_ERRORS);
    if (!$errors || $errors[0]['SQLSTATE'] !== 'IMSSP' || $good !== 'Final') {
        var_dump($errors, $good);
        throw new Exception('Output error was lost or prevented subsequent cleanup');
    }
    echo "$mode: PASS\n";
}

$failedProc = $proc . '_fail';
$stmt = sqlsrv_query($conn, "CREATE PROCEDURE $failedProc @s nvarchar(50) OUTPUT, @fail bit AS
    SET NOCOUNT ON; SELECT 1 AS a;
    IF @fail = 1 THROW 50000, 'Drain failed', 1;
    SET @s = N'Final';");
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
sqlsrv_free_stmt($stmt);
foreach (['drain', 'completion', 'reexecute'] as $mode) {
    $out = '';
    $fail = 1;
    $stmt = sqlsrv_prepare($conn, "{CALL $failedProc(?, ?)}", [
        [&$out, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR(50)],
        [&$fail],
    ]);
    if ($stmt === false || !sqlsrv_execute($stmt)) {
        die(print_r(sqlsrv_errors(), true));
    }
    if ($mode !== 'drain') {
        $next = sqlsrv_next_result($stmt);
        $errors = sqlsrv_errors(SQLSRV_ERR_ERRORS);
        if ($next !== false || !$errors || strpos($errors[0]['message'], 'Drain failed') === false) {
            throw new Exception('Explicit completion did not report the traversal error');
        }
        $out = 'Changed after failure';
    }
    if ($mode === 'reexecute') {
        $fail = 0;
        if (!sqlsrv_execute($stmt)) {
            die(print_r(sqlsrv_errors(), true));
        }
    }
    $expected = $mode === 'reexecute' ? 'Final' : $out;
    sqlsrv_free_stmt($stmt);
    if ($out !== $expected) {
        throw new Exception("Failed $mode finalized an incomplete output");
    }
    echo $mode === 'reexecute' ? "reexecute after failure: PASS\n" : "failed $mode: PASS\n";
}
sqlsrv_close($conn);
?>
--EXPECT--
free: PASS
unwind: PASS
complete: PASS
failed drain: PASS
failed completion: PASS
reexecute after failure: PASS
