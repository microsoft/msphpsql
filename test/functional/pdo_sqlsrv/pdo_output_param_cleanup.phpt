--TEST--
Output parameters are finalized by PDO closeCursor and statement destruction
--SKIPIF--
<?php require('skipif.inc'); ?>
--FILE--
<?php
require_once('MsCommon.inc');

$conn = connect();
$proc = getTempProcName('output_cleanup');
$conn->exec("CREATE PROCEDURE $proc
    @s nvarchar(50) OUTPUT, @io nvarchar(50) OUTPUT,
    @nil nvarchar(50) OUTPUT, @empty nvarchar(50) OUTPUT,
    @bin varbinary(20) OUTPUT, @i int OUTPUT, @n int OUTPUT,
    @flag bit OUTPUT, @sys varchar(50) OUTPUT AS
    SET NOCOUNT ON;
    SELECT 1 AS a; SELECT 2 AS b;
    IF @io <> N'In' THROW 50000, 'Incorrect INOUT input', 1;
    SET @s = N'Zo' + NCHAR(235) + NCHAR(0xD83D) + NCHAR(0xDE00);
    SET @io = N'Out'; SET @nil = NULL; SET @empty = N'';
    SET @bin = 0x41004200FF; SET @i = 42; SET @n = NULL;
    SET @flag = 0; SET @sys = 'ASCII';
    RETURN 7;");

foreach (['close', 'destroy', 'drain'] as $mode) {
    $rc = 0;
    $s = $nil = $empty = $bin = '';
    $io = 'In';
    $i = $n = 0;
    $flag = true;
    $sys = '';
    $stmt = $conn->prepare("{? = CALL $proc(?, ?, ?, ?, ?, ?, ?, ?, ?)}");
    $stmt->bindParam(1, $rc, PDO::PARAM_INT, PDO::SQLSRV_PARAM_OUT_DEFAULT_SIZE);
    $stmt->bindParam(2, $s, PDO::PARAM_STR, 50, PDO::SQLSRV_ENCODING_UTF8);
    $stmt->bindParam(3, $io, PDO::PARAM_STR | PDO::PARAM_INPUT_OUTPUT, 50, PDO::SQLSRV_ENCODING_UTF8);
    $stmt->bindParam(4, $nil, PDO::PARAM_STR, 50, PDO::SQLSRV_ENCODING_UTF8);
    $stmt->bindParam(5, $empty, PDO::PARAM_STR, 50, PDO::SQLSRV_ENCODING_UTF8);
    $stmt->bindParam(6, $bin, PDO::PARAM_STR, 20, PDO::SQLSRV_ENCODING_BINARY);
    $stmt->bindParam(7, $i, PDO::PARAM_INT, PDO::SQLSRV_PARAM_OUT_DEFAULT_SIZE);
    $stmt->bindParam(8, $n, PDO::PARAM_INT, PDO::SQLSRV_PARAM_OUT_DEFAULT_SIZE);
    $stmt->bindParam(9, $flag, PDO::PARAM_BOOL, PDO::SQLSRV_PARAM_OUT_DEFAULT_SIZE);
    $stmt->bindParam(10, $sys, PDO::PARAM_STR, 50, PDO::SQLSRV_ENCODING_SYSTEM);
    $stmt->execute();
    if ($mode === 'close') {
        $stmt->closeCursor();
        $stmt->closeCursor();
        // Re-executing must replace the previous output references and indicators.
        $io = 'In';
        $stmt->execute();
        $stmt->closeCursor();
    } elseif ($mode === 'drain') {
        while ($stmt->nextRowset()) {}
    }
    $stmt = null;
    $actual = [$rc, $s, $io, $nil, $empty, $bin, $i, $n, $flag, $sys];
    $expected = [7, "Zo\u{00EB}\u{1F600}", 'Out', null, '', "A\0B\0\xFF", 42, null, false, 'ASCII'];
    if ($actual !== $expected) {
        var_dump($actual);
        throw new Exception("Incorrect outputs after $mode");
    }
    echo "$mode: PASS\n";
}

if ((int)$conn->query('SELECT 42')->fetchColumn() !== 42) {
    throw new Exception('Connection not reusable');
}
$conn = null;
?>
--EXPECT--
close: PASS
destroy: PASS
drain: PASS
