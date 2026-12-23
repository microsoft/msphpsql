--TEST--
TVP metadata treats type and schema names literally and places columns by ordinal
--DESCRIPTION--
SQLColumns arguments are search patterns. Type and schema names containing _, % or the
pattern escape character must not merge columns from lookalike table types.
--SKIPIF--
<?php require('skipif.inc'); ?>
--FILE--
<?php
require_once('MsCommon.inc');

function checkedQuery($conn, $sql)
{
    $stmt = sqlsrv_query($conn, $sql);
    if ($stmt === false) {
        throw new RuntimeException(print_r(sqlsrv_errors(), true));
    }
    sqlsrv_free_stmt($stmt);
}

function selectTvp($conn, $tvp, $columns)
{
    $stmt = sqlsrv_prepare($conn, "SELECT $columns FROM ? ORDER BY 1", array(array(&$tvp)));
    if ($stmt === false) {
        throw new RuntimeException(print_r(sqlsrv_errors(), true));
    }
    $results = array();
    try {
        // Executing twice also checks metadata reuse on the same statement.
        for ($pass = 0; $pass < 2; $pass++) {
            if (!sqlsrv_execute($stmt)) {
                throw new RuntimeException(print_r(sqlsrv_errors(), true));
            }
            $rows = array();
            while (($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_NUMERIC)) !== null) {
                if ($row === false) {
                    throw new RuntimeException(print_r(sqlsrv_errors(), true));
                }
                $rows[] = $row;
            }
            $results[] = $rows;
        }
    } finally {
        sqlsrv_free_stmt($stmt);
    }
    if ($results[0] !== $results[1]) {
        throw new RuntimeException('Re-execution returned different rows');
    }
    return $results[0];
}

$conn = connect(array('CharacterSet' => 'UTF-8'));
$p = 'srvTvpPattern' . getmypid();
$types = array(
    "dbo.[{$p}_Pair]" => '(a int NOT NULL, b int NOT NULL)',
    "dbo.[{$p}XPair]" => '(x nvarchar(10) NULL, y nvarchar(10) NULL)',
    "dbo.[{$p}%Pct]" => '(pct int NOT NULL)',
    "dbo.[{$p}ZZPct]" => '(z nvarchar(5) NULL, w int NULL)',
    "dbo.[{$p}\\Back]" => '(back int NOT NULL)',
    "[{$p}_s].[{$p}T]" => '(id int NOT NULL, label nvarchar(10) NULL)',
    "[{$p}Xs].[{$p}T]" => '(other bit NULL)',
);
$schemas = array("{$p}_s", "{$p}Xs");
$created = array();
$createdSchemas = array();
try {
    foreach ($schemas as $schema) {
        checkedQuery($conn, "CREATE SCHEMA [$schema]");
        $createdSchemas[] = $schema;
    }
    foreach ($types as $type => $columns) {
        checkedQuery($conn, "CREATE TYPE $type AS TABLE $columns");
        $created[] = $type;
    }

    $cases = array(
        'underscore type' => array(array("{$p}_Pair" => array(array(3, 4), array(1, 2))), 'a, b',
            array(array(1, 2), array(3, 4))),
        'lookalike type' => array(array("{$p}XPair" => array(array('x', 'y'))), 'x, y',
            array(array('x', 'y'))),
        'percent type' => array(array("{$p}%Pct" => array(array(5))), 'pct', array(array(5))),
        'escape character type' => array(array("{$p}\\Back" => array(array(7))), 'back', array(array(7))),
        'underscore schema' => array(array("{$p}T" => array(array(9, 'nine')), "{$p}_s"), 'id, label',
            array(array(9, 'nine'))),
    );
    foreach ($cases as $name => $case) {
        list($tvp, $columns, $expected) = $case;
        try {
            $actual = selectTvp($conn, $tvp, $columns);
            echo $name . ': ' . ($actual === $expected ? 'ok' : 'mismatch ' . json_encode($actual)) . "\n";
        } catch (RuntimeException $e) {
            echo $name . ': ' . preg_replace('/\s+/', ' ', $e->getMessage()) . "\n";
        }
    }
} finally {
    foreach (array_reverse($created) as $type) {
        checkedQuery($conn, "DROP TYPE $type");
    }
    foreach (array_reverse($createdSchemas) as $schema) {
        checkedQuery($conn, "DROP SCHEMA [$schema]");
    }
    sqlsrv_close($conn);
}
?>
--EXPECT--
underscore type: ok
lookalike type: ok
percent type: ok
escape character type: ok
underscore schema: ok
