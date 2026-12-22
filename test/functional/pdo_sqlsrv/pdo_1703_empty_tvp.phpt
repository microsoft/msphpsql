--TEST--
Empty TVPs retain their type and schema in procedure and non-procedure bindings
--ENV--
PHPT_EXEC=true
--SKIPIF--
<?php require('skipif.inc'); ?>
--FILE--
<?php
require_once('MsSetup.inc');

function rows1703($stmt, $columns, $expected)
{
    $names = array();
    for ($i = 0; $i < $stmt->columnCount(); $i++) {
        $names[] = $stmt->getColumnMeta($i)['name'];
    }
    if ($names !== $columns) {
        throw new RuntimeException('Unexpected TVP schema after reuse');
    }
    $bound = array_fill(0, count($columns), null);
    foreach ($columns as $i => $name) {
        if ($name === 'payload') {
            $stmt->bindColumn($i + 1, $bound[$i], PDO::PARAM_STR, 0, PDO::SQLSRV_ENCODING_BINARY);
        } else {
            $type = in_array($name, array('id', 'qty', 'first_id', 'second_id', ''), true) ? PDO::PARAM_INT : PDO::PARAM_STR;
            $stmt->bindColumn($i + 1, $bound[$i], $type);
        }
    }
    $actual = $stmt->fetchAll(PDO::FETCH_NUM);
    if ($actual !== $expected) {
        throw new RuntimeException('TVP values changed after reuse: ' . var_export($actual, true));
    }
    $stmt->closeCursor();
}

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
            if ($schema === $customSchema) {
                foreach (array("{CALL [$sqlSchema].[$proc](?)}", 'SELECT COUNT(*) FROM ?') as $sql) {
                    $stmt = $conn->prepare($sql);
                    foreach (array(array(), array($firstRow)) as $rows) {
                        $stmt->bindValue(1, array($type => $rows), PDO::PARAM_LOB);
                        $stmt->execute();
                        rows1703($stmt, array(''), array(array(count($rows))));
                    }
                    unset($stmt);
                }
            }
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
unset($stmt);
$otherType = $type . '_other';
$conn->exec("CREATE SCHEMA [$customSchema]");
try {
    $conn->exec("CREATE TYPE dbo.[$type] AS TABLE " .
        "(id int NOT NULL, label nvarchar(20), amount decimal(10,2), payload varbinary(max))");
    try {
        $conn->exec("CREATE TYPE [$customSchema].[$type] AS TABLE " .
            "(code varchar(20), qty int, marker char(1), note nvarchar(20))");
        try {
            $tvp = array($type => array(), $customSchema);
            $stmt = $conn->prepare('SELECT * FROM ? ORDER BY 1');
            $stmt->bindParam(1, $tvp, PDO::PARAM_LOB);
            $defaultColumns = array('id', 'label', 'amount', 'payload');
            $customColumns = array('code', 'qty', 'marker', 'note');
            $customRows = array(array('custom', 31, 'C', 'custom schema'));
            $otherRows = array(array('other', 42));
            foreach (array(
                array($customSchema, array(), $customColumns),
                array(null, array(), $defaultColumns),
                array(null, array($firstRow, $secondRow), $defaultColumns),
                array($customSchema, $customRows, $customColumns),
                array(null, array($firstRow), $defaultColumns),
                array($customSchema, array(), $customColumns)
            ) as list($schema, $rows, $columns)) {
                $tvp = array($type => $rows);
                if ($schema !== null) {
                    $tvp[] = $schema;
                }
                $stmt->execute();
                rows1703($stmt, $columns, $rows);
            }
            foreach (array(
                array($type . '_missing' => array()),
                array($type => array(), $customSchema . '_missing')
            ) as $invalid) {
                $tvp = $invalid;
                try {
                    $stmt->execute();
                    throw new RuntimeException('Invalid TVP metadata was accepted');
                } catch (PDOException $e) {
                    if ($e->errorInfo[0] !== 'IMSSP' || $e->errorInfo[1] !== -100) {
                        throw $e;
                    }
                }
                foreach (array(array(), array($firstRow, $secondRow)) as $rows) {
                    $tvp = array($type => $rows);
                    $stmt->execute();
                    rows1703($stmt, $defaultColumns, $rows);
                }
            }
            unset($stmt);
            $conn->exec("CREATE TYPE [$customSchema].[$otherType] AS TABLE (code varchar(20), qty int)");
            try {
                $first = array($type => array(), 'dbo');
                $second = array($otherType => $otherRows, $customSchema);
                $stmt = $conn->prepare('SELECT (SELECT COUNT(*) FROM ?) * 10 + (SELECT COUNT(*) FROM ?)');
                $stmt->bindParam(2, $second, PDO::PARAM_LOB);
                $stmt->bindParam(1, $first, PDO::PARAM_LOB);
                foreach (array(
                    array($first, $second, 1),
                    array($second, $first, 10),
                    array(array($type => array($firstRow), 'dbo'), array($otherType => array(), $customSchema), 10),
                    array(array($otherType => array(), $customSchema), array($type => array($secondRow), 'dbo'), 1)
                ) as list($first, $second, $expected)) {
                    $stmt->execute();
                    rows1703($stmt, array(''), array(array($expected)));
                }
                unset($stmt);
            } finally {
                $conn->exec("DROP TYPE [$customSchema].[$otherType]");
            }
        } finally {
            $conn->exec("DROP TYPE [$customSchema].[$type]");
        }
    } finally {
        $conn->exec("DROP TYPE dbo.[$type]");
    }
} finally {
    $conn->exec("DROP SCHEMA [$customSchema]");
}
$firstSchema = 'pdo1703ambiguousA' . getmypid();
$secondSchema = 'pdo1703ambiguousB' . getmypid();
$ambiguousType = 'pdo1703ambiguousType' . getmypid();
$conn->exec("CREATE SCHEMA [$firstSchema]");
try {
    $conn->exec("CREATE SCHEMA [$secondSchema]");
    try {
        $conn->exec("CREATE TYPE [$firstSchema].[$ambiguousType] AS TABLE (first_id int)");
        $conn->exec("CREATE TYPE [$secondSchema].[$ambiguousType] AS TABLE (second_id int, second_label nvarchar(20))");
        $tvp = array($ambiguousType => array());
        $stmt = $conn->prepare('SELECT * FROM ? ORDER BY 1');
        $stmt->bindParam(1, $tvp, PDO::PARAM_LOB);
        try {
            try {
                $stmt->execute();
                throw new RuntimeException('An ambiguous table type was accepted');
            } catch (PDOException $e) {
                if ($e->errorInfo[0] !== 'IMSSP' || $e->errorInfo[1] !== -100) {
                    throw $e;
                }
            }
            foreach (array(
                array($firstSchema, array('first_id'), array(array(23))),
                array($secondSchema, array('second_id', 'second_label'), array(array(41, 'second schema')))
            ) as list($schema, $columns, $populated)) {
                foreach (array(array(), $populated) as $rows) {
                    $tvp = array($ambiguousType => $rows, $schema);
                    $stmt->execute();
                    rows1703($stmt, $columns, $rows);
                }
            }
        } finally {
            unset($stmt);
        }
    } finally {
        $conn->exec("IF TYPE_ID('$secondSchema.$ambiguousType') IS NOT NULL DROP TYPE [$secondSchema].[$ambiguousType]");
        $conn->exec("IF TYPE_ID('$firstSchema.$ambiguousType') IS NOT NULL DROP TYPE [$firstSchema].[$ambiguousType]");
        $conn->exec("DROP SCHEMA [$secondSchema]");
    }
} finally {
    $conn->exec("DROP SCHEMA [$firstSchema]");
}
echo "Schema, values, distinct types and metadata recovery verified\n";
echo "Ambiguous schemas rejected and explicit-schema retries verified\n";
unset($conn);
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
Schema, values, distinct types and metadata recovery verified
Ambiguous schemas rejected and explicit-schema retries verified
