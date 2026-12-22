--TEST--
PDO output destructors may re-enter the connection during statement cleanup
--SKIPIF--
<?php require('skipif.inc'); ?>
--FILE--
<?php
require_once('MsCommon.inc');

class ReentersOutputConnection {
    private $connection;
    private $integer;

    public function __construct($connection, &$integer) {
        $this->connection = $connection;
        $this->integer = &$integer;
    }

    public function __destruct() {
        if ($this->integer !== 42) {
            throw new Exception('Output destructor ran before finalization completed');
        }
        $stmt = $this->connection->query('SELECT 123');
        if ((int)$stmt->fetchColumn() !== 123) {
            throw new Exception('Reentrant query failed');
        }
        $stmt->closeCursor();
        $GLOBALS['destroyed']++;
    }
}

$destroyed = 0;
foreach ([true, false] as $rowsets) {
    foreach (['destroy', 'unwind'] as $mode) {
        $conn = connect();
        $proc = getTempProcName('output_reentrant');
        $select = $rowsets ? 'SELECT 1 AS marker;' : '';
        $conn->exec("CREATE PROCEDURE $proc
            @s nvarchar(16) OUTPUT, @i int OUTPUT AS
            SET NOCOUNT ON; $select
            SET @s = N'delivered'; SET @i = 42;");
        $text = '';
        $integer = 0;
        $stmt = $conn->prepare("{CALL $proc(?, ?)}");
        $stmt->bindParam(1, $text, PDO::PARAM_STR, 16, PDO::SQLSRV_ENCODING_UTF8);
        $stmt->bindParam(2, $integer, PDO::PARAM_INT, PDO::SQLSRV_PARAM_OUT_DEFAULT_SIZE);
        $stmt->execute();
        $text = new ReentersOutputConnection($conn, $integer);
        if (!$rowsets) {
            unset($text);
        }
        if ($mode === 'destroy') {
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
        if (($rowsets && $text !== 'delivered') || $integer !== 42 ||
            (int)$conn->query('SELECT 456')->fetchColumn() !== 456) {
            throw new Exception("Incomplete cleanup after $mode");
        }
        $conn = null;
        echo "$mode: PASS\n";
    }
}
if ($destroyed !== 4) {
    throw new Exception('Output destructors did not run exactly once');
}
?>
--EXPECT--
destroy: PASS
unwind: PASS
destroy: PASS
unwind: PASS
