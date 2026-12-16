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

function rows1703($stmt, $columns, $expected)
{
    $metadata = sqlsrv_field_metadata($stmt);
    if ($metadata === false || array_column($metadata, 'Name') !== $columns) {
        throw new RuntimeException('Unexpected TVP schema after reuse');
    }
    $actual = array();
    while (($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_NUMERIC)) !== null) {
        if ($row === false) {
            throw new RuntimeException(print_r(sqlsrv_errors(), true));
        }
        $actual[] = $row;
    }
    if ($actual !== $expected) {
        throw new RuntimeException('TVP values changed after reuse: ' . var_export($actual, true));
    }
    while (sqlsrv_next_result($stmt) === true) {
    }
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
            if ($schema === $customSchema) {
                foreach (array("{CALL [$sqlSchema].[$proc](?)}", 'SELECT COUNT(*) FROM ?') as $sql) {
                    foreach (array(array(), array($firstRow)) as $rows) {
                        $implicit = array($type => $rows);
                        $stmt = query1703($conn, $sql, array(array($implicit)));
                        rows1703($stmt, array(''), array(array(count($rows))));
                        sqlsrv_free_stmt($stmt);
                    }
                }
            }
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

$otherType = $type . '_other';
sqlsrv_free_stmt(query1703($conn, "CREATE SCHEMA [$customSchema]"));
try {
    sqlsrv_free_stmt(query1703($conn, "CREATE TYPE dbo.[$type] AS TABLE " .
        "(id int NOT NULL, label nvarchar(20), amount decimal(10,2), payload varbinary(max))"));
    try {
        sqlsrv_free_stmt(query1703($conn, "CREATE TYPE [$customSchema].[$type] AS TABLE " .
            "(code varchar(20), qty int, marker char(1), note nvarchar(20))"));
        try {
            $tvp = array($type => array(), $customSchema);
            $stmt = sqlsrv_prepare($conn, 'SELECT * FROM ? ORDER BY 1', array(array(&$tvp)));
            if ($stmt === false) {
                throw new RuntimeException(print_r(sqlsrv_errors(), true));
            }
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
                if (!sqlsrv_execute($stmt)) {
                    throw new RuntimeException(print_r(sqlsrv_errors(), true));
                }
                rows1703($stmt, $columns, $rows);
            }
            foreach (array(
                array($type . '_missing' => array()),
                array($type => array(), $customSchema . '_missing')
            ) as $invalid) {
                $tvp = $invalid;
                if (sqlsrv_execute($stmt) !== false) {
                    throw new RuntimeException('Invalid TVP metadata was accepted');
                }
                $error = sqlsrv_errors(SQLSRV_ERR_ERRORS)[0];
                if ($error['SQLSTATE'] !== 'IMSSP' || $error['code'] !== -124) {
                    throw new RuntimeException(print_r(sqlsrv_errors(), true));
                }
                foreach (array(array(), array($firstRow, $secondRow)) as $rows) {
                    $tvp = array($type => $rows);
                    if (!sqlsrv_execute($stmt)) {
                        throw new RuntimeException(print_r(sqlsrv_errors(), true));
                    }
                    rows1703($stmt, $defaultColumns, $rows);
                }
            }
            sqlsrv_free_stmt($stmt);
            sqlsrv_free_stmt(query1703($conn, "CREATE TYPE [$customSchema].[$otherType] AS TABLE (code varchar(20), qty int)"));
            try {
                $first = array($type => array(), 'dbo');
                $second = array($otherType => $otherRows, $customSchema);
                $stmt = sqlsrv_prepare($conn, 'SELECT (SELECT COUNT(*) FROM ?) * 10 + (SELECT COUNT(*) FROM ?)',
                    array(array(&$first), array(&$second)));
                if ($stmt === false) {
                    throw new RuntimeException(print_r(sqlsrv_errors(), true));
                }
                foreach (array(
                    array($first, $second, 1),
                    array($second, $first, 10),
                    array(array($type => array($firstRow), 'dbo'), array($otherType => array(), $customSchema), 10),
                    array(array($otherType => array(), $customSchema), array($type => array($secondRow), 'dbo'), 1)
                ) as list($first, $second, $expected)) {
                    if (!sqlsrv_execute($stmt)) {
                        throw new RuntimeException(print_r(sqlsrv_errors(), true));
                    }
                    rows1703($stmt, array(''), array(array($expected)));
                }
                sqlsrv_free_stmt($stmt);
            } finally {
                sqlsrv_free_stmt(query1703($conn, "DROP TYPE [$customSchema].[$otherType]"));
            }
        } finally {
            sqlsrv_free_stmt(query1703($conn, "DROP TYPE [$customSchema].[$type]"));
        }
    } finally {
        sqlsrv_free_stmt(query1703($conn, "DROP TYPE dbo.[$type]"));
    }
} finally {
    sqlsrv_free_stmt(query1703($conn, "DROP SCHEMA [$customSchema]"));
}
$firstSchema = 'srv1703ambiguousA' . getmypid();
$secondSchema = 'srv1703ambiguousB' . getmypid();
$ambiguousType = 'srv1703ambiguousType' . getmypid();
sqlsrv_free_stmt(query1703($conn, "CREATE SCHEMA [$firstSchema]"));
try {
    sqlsrv_free_stmt(query1703($conn, "CREATE SCHEMA [$secondSchema]"));
    try {
        sqlsrv_free_stmt(query1703($conn, "CREATE TYPE [$firstSchema].[$ambiguousType] AS TABLE (first_id int)"));
        sqlsrv_free_stmt(query1703($conn, "CREATE TYPE [$secondSchema].[$ambiguousType] AS TABLE (second_id int, second_label nvarchar(20))"));
        $tvp = array($ambiguousType => array());
        $stmt = sqlsrv_prepare($conn, 'SELECT * FROM ? ORDER BY 1', array(array(&$tvp)));
        if ($stmt === false) {
            throw new RuntimeException(print_r(sqlsrv_errors(), true));
        }
        try {
            if (sqlsrv_execute($stmt) !== false) {
                throw new RuntimeException('An ambiguous table type was accepted');
            }
            $error = sqlsrv_errors(SQLSRV_ERR_ERRORS)[0];
            if ($error['SQLSTATE'] !== 'IMSSP' || $error['code'] !== -124) {
                throw new RuntimeException(print_r(sqlsrv_errors(), true));
            }
            foreach (array(
                array($firstSchema, array('first_id'), array(array(23))),
                array($secondSchema, array('second_id', 'second_label'), array(array(41, 'second schema')))
            ) as list($schema, $columns, $populated)) {
                foreach (array(array(), $populated) as $rows) {
                    $tvp = array($ambiguousType => $rows, $schema);
                    if (!sqlsrv_execute($stmt)) {
                        throw new RuntimeException(print_r(sqlsrv_errors(), true));
                    }
                    rows1703($stmt, $columns, $rows);
                }
            }
        } finally {
            sqlsrv_free_stmt($stmt);
        }
    } finally {
        sqlsrv_free_stmt(query1703($conn, "IF TYPE_ID('$secondSchema.$ambiguousType') IS NOT NULL DROP TYPE [$secondSchema].[$ambiguousType]"));
        sqlsrv_free_stmt(query1703($conn, "IF TYPE_ID('$firstSchema.$ambiguousType') IS NOT NULL DROP TYPE [$firstSchema].[$ambiguousType]"));
        sqlsrv_free_stmt(query1703($conn, "DROP SCHEMA [$secondSchema]"));
    }
} finally {
    sqlsrv_free_stmt(query1703($conn, "DROP SCHEMA [$firstSchema]"));
}
echo "Schema, values, distinct types and metadata recovery verified\n";
echo "Ambiguous schemas rejected and explicit-schema retries verified\n";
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
Schema, values, distinct types and metadata recovery verified
Ambiguous schemas rejected and explicit-schema retries verified
