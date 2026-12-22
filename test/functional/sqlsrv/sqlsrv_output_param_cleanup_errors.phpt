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

foreach (['free', 'unwind'] as $mode) {
    $out = $good = '';
    $stmt = sqlsrv_query($conn, "{CALL $proc(?, ?)}", [
        [&$out, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR(3)],
        [&$good, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR(50)],
    ]);
    if ($stmt === false) {
        die(print_r(sqlsrv_errors(), true));
    }
    if ($mode === 'free') {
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
$stmt = sqlsrv_query($conn, "CREATE PROCEDURE $failedProc @s nvarchar(50) OUTPUT AS
    SET NOCOUNT ON; SELECT 1 AS a; THROW 50000, 'Drain failed', 1;");
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
sqlsrv_free_stmt($stmt);
$out = '';
$stmt = sqlsrv_query($conn, "{CALL $failedProc(?)}", [
    [&$out, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR(50)],
]);
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
$before = bin2hex($out);
sqlsrv_free_stmt($stmt);
if (bin2hex($out) !== $before) {
    throw new Exception('Failed drain finalized an incomplete output');
}
echo "failed drain: PASS\n";
sqlsrv_close($conn);
?>
--EXPECT--
free: PASS
unwind: PASS
failed drain: PASS
