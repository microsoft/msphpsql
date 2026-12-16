--TEST--
Empty TVPs retain their type and schema in procedure and non-procedure bindings
--ENV--
PHPT_EXEC=true
--SKIPIF--
<?php require('skipif.inc'); ?>
--FILE--
<?php
require_once('MsSetup.inc');

$conn = new PDO("sqlsrv:Server=$server;Database=$databaseName;Encrypt=$encrypt", $uid, $pwd);
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$type = 'pdo_1703_type_' . getmypid();
$proc = 'pdo_1703_proc_' . getmypid();
$customSchema = 'pdo 1703 schema ' . getmypid();
$firstRow = array(7, 'first', '1.25', "\0\xff");
$secondRow = array(9, 'second', '2.50', null);

foreach (array(null, 'dbo', $customSchema) as $schema) {
    $sqlSchema = $schema === null ? 'dbo' : $schema;
    if ($schema === $customSchema) {
        $conn->exec("CREATE SCHEMA [$sqlSchema]");
    }
    $conn->exec("CREATE TYPE [$sqlSchema].[$type] AS TABLE " .
        "(id int NOT NULL, label nvarchar(20) NOT NULL, amount decimal(10,2) NULL, payload varbinary(max) NULL)");
    try {
        $conn->exec("CREATE PROCEDURE [$sqlSchema].[$proc] @items [$sqlSchema].[$type] READONLY AS SELECT COUNT(*) FROM @items");
        try {
            $tvp = array($type => array());
            if ($schema !== null) {
                $tvp[] = $schema;
            }
            foreach (array("{CALL [$sqlSchema].[$proc](?)}", 'SELECT COUNT(*) FROM ?') as $sql) {
                $stmt = $conn->prepare($sql);
                $stmt->bindValue(1, $tvp, PDO::PARAM_LOB);
                $stmt->execute();
                echo $stmt->fetchColumn() . "\n";
                $stmt->closeCursor();

                $stmt = $conn->prepare($sql);
                $stmt->bindParam(1, $tvp, PDO::PARAM_LOB);
                if ($schema === null && $sql === 'SELECT COUNT(*) FROM ?') {
                    // Warm eight executions, then bound allocations over 128 empty reuses.
                    for ($iteration = 0; $iteration < 136; $iteration++) {
                        $stmt->execute();
                        $count = $stmt->fetchColumn();
                        if ($count === false || (int)$count !== 0) {
                            throw new RuntimeException('Expected an empty TVP during repeated reuse');
                        }
                        $stmt->closeCursor();
                        if ($iteration === 7) {
                            $memoryBefore = memory_get_usage();
                        }
                    }
                    if (memory_get_usage() - $memoryBefore > 65536) {
                        throw new RuntimeException('Empty TVP reuse retained column allocations');
                    }
                }
                foreach (array(array(), array($firstRow), array($firstRow, $secondRow), array()) as $rows) {
                    $tvp[$type] = $rows;
                    $stmt->execute();
                    echo $stmt->fetchColumn() . "\n";
                    $stmt->closeCursor();
                }
                unset($stmt);
            }
            $populated = $tvp;
            $populated[$type] = array($firstRow, $secondRow);
            $first = $tvp;
            $second = $populated;
            $offset = 10;
            $stmt = $conn->prepare('SELECT (SELECT COUNT(*) FROM ?) + (SELECT COUNT(*) FROM ?) + ?');
            $stmt->bindParam(3, $offset, PDO::PARAM_INT);
            $stmt->bindParam(2, $second, PDO::PARAM_LOB);
            $stmt->bindParam(1, $first, PDO::PARAM_LOB);
            foreach (array(array($tvp, $populated), array($populated, $tvp)) as $inputs) {
                list($first, $second) = $inputs;
                $stmt->execute();
                echo $stmt->fetchColumn() . "\n";
                $stmt->closeCursor();
            }
            unset($stmt);
            $divisor = 0;
            $tvp = $populated;
            $stmt = $conn->prepare('SELECT 10 / ? + COUNT(*) FROM ?');
            $stmt->bindParam(2, $tvp, PDO::PARAM_LOB);
            $stmt->bindParam(1, $divisor, PDO::PARAM_INT);
            try {
                $stmt->execute();
                throw new RuntimeException('Expected a divide-by-zero error');
            } catch (PDOException $e) {
                if ($e->errorInfo[1] !== 8134) {
                    throw $e;
                }
            }
            $divisor = 2;
            foreach (array(array(), array($firstRow, $secondRow), array()) as $rows) {
                $tvp[$type] = $rows;
                $stmt->execute();
                echo "Recovered " . $stmt->fetchColumn() . "\n";
                $stmt->closeCursor();
            }
            unset($stmt);
        } finally {
            $conn->exec("DROP PROCEDURE [$sqlSchema].[$proc]");
        }
    } finally {
        $conn->exec("DROP TYPE [$sqlSchema].[$type]");
        if ($schema === $customSchema) {
            $conn->exec("DROP SCHEMA [$sqlSchema]");
        }
    }
}

try {
    $stmt = $conn->prepare('SELECT COUNT(*) FROM ?');
    $stmt->bindValue(1, array($type => array()), PDO::PARAM_LOB);
    $stmt->execute();
    throw new RuntimeException('An unknown empty table type was accepted');
} catch (PDOException $e) {
    echo "Invalid type rejected\n";
}
unset($stmt, $conn);
?>
--EXPECT--
0
0
1
2
0
0
0
1
2
0
12
12
Recovered 5
Recovered 7
Recovered 5
0
0
1
2
0
0
0
1
2
0
12
12
Recovered 5
Recovered 7
Recovered 5
0
0
1
2
0
0
0
1
2
0
12
12
Recovered 5
Recovered 7
Recovered 5
Invalid type rejected
