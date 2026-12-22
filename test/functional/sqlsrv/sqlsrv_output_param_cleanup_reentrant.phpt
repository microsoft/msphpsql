--TEST--
Output destructors may close the connection after SQLSRV statement teardown
--SKIPIF--
<?php require('skipif.inc'); ?>
--FILE--
<?php
require_once('MsCommon.inc');

class ClosesOutputConnection {
    private $connection;

    public function __construct(&$connection) {
        $this->connection = &$connection;
    }

    public function __destruct() {
        sqlsrv_close($this->connection);
        $GLOBALS['destroyed']++;
    }
}

$destroyed = 0;
foreach ([
    [true, 'free'], [true, 'destroy'], [true, 'unwind'],
    [false, 'free'], [false, 'destroy'], [false, 'unwind'],
] as [$rowsets, $mode]) {
    $conn = connect();
    $proc = getTempProcName('output_reentrant');
    $select = $rowsets ? 'SELECT 1 AS marker;' : '';
    $stmt = sqlsrv_query($conn, "CREATE PROCEDURE $proc
        @s nvarchar(16) OUTPUT, @i int OUTPUT AS
        SET NOCOUNT ON; $select
        SET @s = N'delivered'; SET @i = 42;");
    if ($stmt === false) {
        die(print_r(sqlsrv_errors(), true));
    }
    sqlsrv_free_stmt($stmt);

    $text = '';
    $integer = 0;
    $stmt = sqlsrv_query($conn, "{CALL $proc(?, ?)}", [
        [&$text, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR(16)],
        [&$integer, SQLSRV_PARAM_OUT],
    ]);
    if ($stmt === false) {
        die(print_r(sqlsrv_errors(), true));
    }
    $text = new ClosesOutputConnection($conn);
    if (!$rowsets) {
        unset($text);
    }
    if ($mode === 'free') {
        sqlsrv_free_stmt($stmt);
    } elseif ($mode === 'destroy') {
        unset($stmt);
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
    if (($rowsets && $text !== 'delivered') || $integer !== 42 || is_resource($conn)) {
        throw new Exception("Incomplete cleanup after $mode");
    }
    echo "$mode: PASS\n";
}
if ($destroyed !== 6) {
    throw new Exception('Output destructors did not run exactly once');
}
?>
--EXPECT--
free: PASS
destroy: PASS
unwind: PASS
free: PASS
destroy: PASS
unwind: PASS
