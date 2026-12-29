--TEST--
SQLSRV table-valued parameters with native json columns
--DESCRIPTION--
SQL Server's exact-name table type catalog omits json columns, so the driver identifies
them from the type's own columns. Covers json columns before, between and after other
columns, json-only types, names that take either catalog path, NULL, NULL-first and
all-NULL columns, long Unicode values, empty TVPs, stored procedures, direct queries,
malformed values with statement reuse, and the CHAR connection encoding.
--SKIPIF--
<?php $jsonRequirement = 'native'; require('skipif_json.inc'); ?>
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

function fetchRows($stmt)
{
    $rows = array();
    while (($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_NUMERIC)) !== null) {
        if ($row === false) {
            throw new RuntimeException(print_r(sqlsrv_errors(), true));
        }
        $rows[] = $row;
    }
    return $rows;
}

function lastError()
{
    $errors = sqlsrv_errors();
    return $errors[0]['SQLSTATE'] . ' ' . $errors[0]['code'];
}

function report($label, $actual, $expected)
{
    echo $label, ': ', $actual === $expected ? 'ok' : 'mismatch ' . json_encode($actual), "\n";
}

// Executes twice on the same prepared statement and requires identical results.
function selectTvp($conn, $sql, $tvp)
{
    $stmt = sqlsrv_prepare($conn, $sql, array(array(&$tvp, SQLSRV_PARAM_IN)));
    if ($stmt === false) {
        throw new RuntimeException(print_r(sqlsrv_errors(), true));
    }
    $results = array();
    for ($pass = 0; $pass < 2; $pass++) {
        if (!sqlsrv_execute($stmt)) {
            $error = lastError();
            sqlsrv_free_stmt($stmt);
            return $error;
        }
        $results[] = fetchRows($stmt);
    }
    sqlsrv_free_stmt($stmt);
    return $results[0] === $results[1] ? $results[0] : 'different results on re-execution';
}

$conn = connect(array('CharacterSet' => 'UTF-8'));
$p = 'srvTvpJson' . getmypid();
$long = '{"t":"' . str_repeat("\u{e9}\u{6f22}\u{1f600}", 6000) . '"}';
$types = array(
    "[{$p}Mixed]" => '(id int NOT NULL, doc json NULL, label nvarchar(30) NULL)',
    "[{$p}_Mixed]" => '(id int NOT NULL, doc json NULL, label nvarchar(30) NULL)',
    "[{$p}Docs]" => '(doc json NULL)',
    "[{$p}Edges]" => '(head json NULL, id int NOT NULL, tail json NULL)',
    "[{$p}Tail]" => '(id int NOT NULL, doc json NULL)',
);
$table = "{$p}Target";
$proc = "{$p}Insert";
$created = array();
try {
    foreach ($types as $type => $columns) {
        checkedQuery($conn, "CREATE TYPE dbo.$type AS TABLE $columns");
        $created[] = $type;
    }
    checkedQuery($conn, "CREATE TABLE [$table] (id int NOT NULL, doc json NULL, label nvarchar(30) NULL)");
    checkedQuery($conn, "CREATE PROCEDURE [$proc] @rows [{$p}Mixed] READONLY AS INSERT INTO [$table] SELECT id, doc, label FROM @rows");

    $rows = array(
        array(3, $long, 'long'),
        array(1, '{"a": 1, "b" : [true, null]}', 'spaced'),
        array(2, null, null),
        array(4, '[]', "\u{fc}ber"),
    );
    $expected = array(
        array(1, '{"a":1,"b":[true,null]}', 'spaced'),
        array(2, null, null),
        array(3, $long, 'long'),
        array(4, '[]', "\u{fc}ber"),
    );
    $mixedSql = 'SELECT id, CAST(doc AS nvarchar(max)), label FROM ? ORDER BY id';
    report('exact-name mixed', selectTvp($conn, $mixedSql, array("{$p}Mixed" => $rows)), $expected);
    report('pattern-name mixed', selectTvp($conn, $mixedSql, array("{$p}_Mixed" => $rows, 'dbo')), $expected);

    report('json only', selectTvp($conn, 'SELECT CAST(doc AS nvarchar(max)) FROM ? ORDER BY 1',
        array("{$p}Docs" => array(array('{"x":1}'), array(null)))), array(array(null), array('{"x":1}')));

    report('json first and last', selectTvp($conn,
        'SELECT CAST(head AS nvarchar(max)), id, CAST(tail AS nvarchar(max)) FROM ? ORDER BY id',
        array("{$p}Edges" => array(array(null, 1, null), array('{"h":2}', 2, null)))),
        array(array(null, 1, null), array('{"h":2}', 2, null)));

    report('json last', selectTvp($conn, 'SELECT id, CAST(doc AS nvarchar(max)) FROM ? ORDER BY id',
        array("{$p}Tail" => array(array(2, '{"t":2}'), array(1, null)))), array(array(1, null), array(2, '{"t":2}')));

    report('empty', selectTvp($conn, 'SELECT COUNT(*) FROM ?', array("{$p}Mixed" => array())), array(array(0)));
    report('empty json last', selectTvp($conn, 'SELECT COUNT(*) FROM ?', array("{$p}Tail" => array())), array(array(0)));
    report('empty json last with schema', selectTvp($conn, 'SELECT COUNT(*) FROM ?', array("{$p}Tail" => array(), 'dbo')), array(array(0)));

    $stmt = sqlsrv_query($conn, "{call [$proc](?)}", array(array(array("{$p}Mixed" => $rows), SQLSRV_PARAM_IN)));
    echo 'procedure: ', $stmt === false ? lastError() : 'ok', "\n";
    $stmt = sqlsrv_query($conn, "SELECT id, CAST(doc AS nvarchar(max)), label FROM [$table] ORDER BY id");
    report('procedure rows', fetchRows($stmt), $expected);
    $stmt = sqlsrv_query($conn, "SELECT TYPE_NAME(system_type_id) FROM sys.columns WHERE object_id = OBJECT_ID('$table') AND name = 'doc'");
    report('target column type', fetchRows($stmt), array(array('json')));

    // A malformed value fails on the server; the statement remains reusable.
    $tvp = array("{$p}Mixed" => array(array(5, '{"a":', 'bad')));
    $stmt = sqlsrv_prepare($conn, "{call [$proc](?)}", array(array(&$tvp, SQLSRV_PARAM_IN)));
    echo 'malformed: ', sqlsrv_execute($stmt) ? 'ACCEPTED' : lastError(), "\n";
    $tvp = array("{$p}Mixed" => array(array(6, '{"ok":true}', 'reused')));
    echo 'reuse after malformed: ', sqlsrv_execute($stmt) ? 'ok' : lastError(), "\n";
    sqlsrv_free_stmt($stmt);
    $stmt = sqlsrv_query($conn, "SELECT id, CAST(doc AS nvarchar(max)) FROM [$table] WHERE id > 4 ORDER BY id");
    report('rows after reuse', fetchRows($stmt), array(array(6, '{"ok":true}')));

    // The CHAR encoding sends ASCII json through the client code page.
    $charConn = connect();
    report('char encoding', selectTvp($charConn, $mixedSql, array("{$p}Mixed" => array(array(7, '{"c":"x"}', 'char')))),
        array(array(7, '{"c":"x"}', 'char')));
    sqlsrv_close($charConn);
} finally {
    checkedQuery($conn, "DROP PROCEDURE IF EXISTS [$proc]");
    checkedQuery($conn, "DROP TABLE IF EXISTS [$table]");
    foreach (array_reverse($created) as $type) {
        checkedQuery($conn, "DROP TYPE dbo.$type");
    }
    sqlsrv_close($conn);
}
?>
--EXPECT--
exact-name mixed: ok
pattern-name mixed: ok
json only: ok
json first and last: ok
json last: ok
empty: ok
empty json last: ok
empty json last with schema: ok
procedure: ok
procedure rows: ok
target column type: ok
malformed: 42000 13609
reuse after malformed: ok
rows after reuse: ok
char encoding: ok
