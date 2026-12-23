--TEST--
Cancelled SQLSRV executions do not finalize outputs during statement destruction
--SKIPIF--
<?php require('skipif.inc'); ?>
--FILE--
<?php
require_once('MsCommon.inc');

$conn = connect();
$proc = getTempProcName('output_cancel');
$stmt = sqlsrv_query($conn, "CREATE PROCEDURE $proc @s nvarchar(16) OUTPUT AS
    SET NOCOUNT ON; SELECT 1 AS marker; SET @s = N'delivered';");
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
sqlsrv_free_stmt($stmt);

foreach (['free', 'destroy', 'reexecute'] as $mode) {
    $text = '';
    $stmt = sqlsrv_prepare($conn, "{CALL $proc(?)}", [
        [&$text, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR(16)],
    ]);
    if ($stmt === false || !sqlsrv_execute($stmt) || !sqlsrv_cancel($stmt)) {
        die(print_r(sqlsrv_errors(), true));
    }
    // The application may change the output after cancellation; cleanup must not overwrite it.
    $text = 'cancelled';
    if ($mode === 'reexecute' && !sqlsrv_execute($stmt)) {
        die(print_r(sqlsrv_errors(), true));
    }
    if ($mode === 'destroy') {
        unset($stmt);
    } else {
        sqlsrv_free_stmt($stmt);
    }
    $expected = $mode === 'reexecute' ? 'delivered' : 'cancelled';
    if ($text !== $expected) {
        throw new Exception("Incorrect output after $mode");
    }
    echo "$mode: PASS\n";
}
sqlsrv_close($conn);
?>
--EXPECT--
free: PASS
destroy: PASS
reexecute: PASS
