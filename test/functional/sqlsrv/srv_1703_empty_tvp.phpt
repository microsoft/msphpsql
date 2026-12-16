--TEST--
Empty TVPs retain their type and schema in procedure and non-procedure bindings
--ENV--
PHPT_EXEC=true
--SKIPIF--
<?php require('skipif.inc'); ?>
--FILE--
<?php
require_once('MsCommon.inc');

function query1703($conn, $sql, $params = array())
{
    $stmt = sqlsrv_query($conn, $sql, $params);
    if ($stmt === false) {
        throw new RuntimeException(print_r(sqlsrv_errors(), true));
    }
    return $stmt;
}

function count1703($stmt)
{
    $row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_NUMERIC);
    if ($row === false || $row === null) {
        throw new RuntimeException(print_r(sqlsrv_errors(), true));
    }
    echo $row[0] . "\n";
}

$conn = connect();
$type = 'srv_1703_type_' . getmypid();
$proc = 'srv_1703_proc_' . getmypid();
$customSchema = 'srv 1703 schema ' . getmypid();
$firstRow = array(7, 'first', '1.25', "\0\xff");
$secondRow = array(9, 'second', '2.50', null);

foreach (array(null, 'dbo', $customSchema) as $schema) {
    $sqlSchema = $schema === null ? 'dbo' : $schema;
    if ($schema === $customSchema) {
        sqlsrv_free_stmt(query1703($conn, "CREATE SCHEMA [$sqlSchema]"));
    }
    sqlsrv_free_stmt(query1703($conn, "CREATE TYPE [$sqlSchema].[$type] AS TABLE " .
        "(id int NOT NULL, label nvarchar(20) NOT NULL, amount decimal(10,2) NULL, payload varbinary(max) NULL)"));
    try {
        sqlsrv_free_stmt(query1703($conn, "CREATE PROCEDURE [$sqlSchema].[$proc] @items [$sqlSchema].[$type] READONLY AS SELECT COUNT(*) FROM @items"));
        try {
            $tvp = array($type => array());
            if ($schema !== null) {
                $tvp[] = $schema;
            }
            $params = array(array(&$tvp, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_TABLE, SQLSRV_SQLTYPE_TABLE));
            foreach (array("{CALL [$sqlSchema].[$proc](?)}", 'SELECT COUNT(*) FROM ?') as $sql) {
                $stmt = query1703($conn, $sql, $params);
                count1703($stmt);
                sqlsrv_free_stmt($stmt);

                $stmt = sqlsrv_prepare($conn, $sql, $params);
                if ($stmt === false) {
                    throw new RuntimeException(print_r(sqlsrv_errors(), true));
                }
                if ($schema === null && $sql === 'SELECT COUNT(*) FROM ?') {
                    // Warm eight executions, then bound allocations over 128 empty reuses.
                    for ($iteration = 0; $iteration < 136; $iteration++) {
                        if (!sqlsrv_execute($stmt)) {
                            throw new RuntimeException(print_r(sqlsrv_errors(), true));
                        }
                        $row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_NUMERIC);
                        if ($row === false || $row === null || (int)$row[0] !== 0) {
                            throw new RuntimeException('Expected an empty TVP during repeated reuse');
                        }
                        while (sqlsrv_next_result($stmt) === true) {
                        }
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
                    if (!sqlsrv_execute($stmt)) {
                        throw new RuntimeException(print_r(sqlsrv_errors(), true));
                    }
                    count1703($stmt);
                    while (sqlsrv_next_result($stmt) === true) {
                    }
                }
                sqlsrv_free_stmt($stmt);
            }
            $populated = $tvp;
            $populated[$type] = array($firstRow, $secondRow);
            $first = $tvp;
            $second = $populated;
            $offset = 10;
            $stmt = sqlsrv_prepare($conn, 'SELECT (SELECT COUNT(*) FROM ?) + (SELECT COUNT(*) FROM ?) + ?',
                array(array(&$first), array(&$second), &$offset));
            if ($stmt === false) {
                throw new RuntimeException(print_r(sqlsrv_errors(), true));
            }
            foreach (array(array($tvp, $populated), array($populated, $tvp)) as $inputs) {
                list($first, $second) = $inputs;
                if (!sqlsrv_execute($stmt)) {
                    throw new RuntimeException(print_r(sqlsrv_errors(), true));
                }
                count1703($stmt);
                while (sqlsrv_next_result($stmt) === true) {
                }
            }
            sqlsrv_free_stmt($stmt);
            $divisor = 0;
            $tvp = $populated;
            $stmt = sqlsrv_prepare($conn, 'SELECT 10 / ? + COUNT(*) FROM ?',
                array(&$divisor, array(&$tvp, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_TABLE, SQLSRV_SQLTYPE_TABLE)));
            if ($stmt === false) {
                throw new RuntimeException(print_r(sqlsrv_errors(), true));
            }
            if (sqlsrv_execute($stmt) !== false ||
                !in_array(8134, array_column(sqlsrv_errors(SQLSRV_ERR_ERRORS), 'code'))) {
                throw new RuntimeException('Expected a divide-by-zero error');
            }
            $divisor = 2;
            foreach (array(array(), array($firstRow, $secondRow), array()) as $rows) {
                $tvp[$type] = $rows;
                if (!sqlsrv_execute($stmt)) {
                    throw new RuntimeException(print_r(sqlsrv_errors(), true));
                }
                echo "Recovered ";
                count1703($stmt);
                while (sqlsrv_next_result($stmt) === true) {
                }
            }
            sqlsrv_free_stmt($stmt);
        } finally {
            sqlsrv_free_stmt(query1703($conn, "DROP PROCEDURE [$sqlSchema].[$proc]"));
        }
    } finally {
        sqlsrv_free_stmt(query1703($conn, "DROP TYPE [$sqlSchema].[$type]"));
        if ($schema === $customSchema) {
            sqlsrv_free_stmt(query1703($conn, "DROP SCHEMA [$sqlSchema]"));
        }
    }
}

$stmt = sqlsrv_query($conn, 'SELECT COUNT(*) FROM ?', array(array(array($type => array()))));
if ($stmt !== false) {
    throw new RuntimeException('An unknown empty table type was accepted');
}
echo "Invalid type rejected\n";
sqlsrv_close($conn);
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
