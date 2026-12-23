--TEST--
Output parameters are finalized when SQLSRV statements are freed or destroyed
--SKIPIF--
<?php require('skipif.inc'); ?>
--FILE--
<?php
require_once('MsCommon.inc');

$conn = connect();
$proc = getTempProcName('output_cleanup');
$sql = "CREATE PROCEDURE $proc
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
    RETURN 7;";
$stmt = sqlsrv_query($conn, $sql);
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
sqlsrv_free_stmt($stmt);

foreach (['free', 'destroy', 'drain'] as $mode) {
    $rc = 0;
    $s = $nil = $empty = $bin = '';
    $io = 'In';
    $i = $n = 0;
    $flag = true;
    $sys = '';
    $params = [
        [&$rc, SQLSRV_PARAM_OUT],
        [&$s, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR(50)],
        [&$io, SQLSRV_PARAM_INOUT, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR(50)],
        [&$nil, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR(50)],
        [&$empty, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR(50)],
        [&$bin, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_STRING(SQLSRV_ENC_BINARY), SQLSRV_SQLTYPE_VARBINARY(20)],
        [&$i, SQLSRV_PARAM_OUT],
        [&$n, SQLSRV_PARAM_OUT],
        [&$flag, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_INT, SQLSRV_SQLTYPE_BIT],
        [&$sys, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_STRING(SQLSRV_ENC_CHAR), SQLSRV_SQLTYPE_VARCHAR(50)],
    ];
    $stmt = sqlsrv_prepare($conn, "{? = CALL $proc(?, ?, ?, ?, ?, ?, ?, ?, ?)}", $params);
    if ($stmt === false || !sqlsrv_execute($stmt)) {
        die(print_r(sqlsrv_errors(), true));
    }
    if ($mode === 'drain') {
        do {
            $next = sqlsrv_next_result($stmt);
            if ($next === false) {
                die(print_r(sqlsrv_errors(), true));
            }
        } while ($next !== null);
    }
    if ($mode === 'destroy') {
        unset($stmt);
    } else {
        sqlsrv_free_stmt($stmt);
    }
    $actual = [$rc, $s, $io, $nil, $empty, $bin, $i, $n, $flag, $sys];
    $expected = [7, "Zo\u{00EB}\u{1F600}", 'Out', null, '', "A\0B\0\xFF", 42, null, false, 'ASCII'];
    if ($actual !== $expected) {
        var_dump($actual);
        throw new Exception("Incorrect outputs after $mode");
    }
    echo "$mode: PASS\n";
}

$stmt = sqlsrv_query($conn, 'SELECT 42');
sqlsrv_fetch($stmt);
if (sqlsrv_get_field($stmt, 0) !== 42) {
    throw new Exception('Connection not reusable');
}
sqlsrv_free_stmt($stmt);
sqlsrv_close($conn);
?>
--EXPECT--
free: PASS
destroy: PASS
drain: PASS
