--TEST--
SQLSRV table-valued parameters with json columns fail cleanly when the ODBC driver lacks the json type
--DESCRIPTION--
Runs only when the server supports json but the ODBC driver describes it as a character
type. Json table type columns are still bound as json, so the driver reports its error
instead of the values being sent as text or shifted into other columns. Ordinary TVPs
and the failed statement remain usable.
--SKIPIF--
<?php $jsonRequirement = 'text'; require('skipif_json.inc'); ?>
--FILE--
<?php
require_once('MsCommon.inc');

function checkedQuery($conn, $sql)
{
    $stmt = sqlsrv_query($conn, $sql);
    if ($stmt === false) {
        throw new RuntimeException(print_r(sqlsrv_errors(), true));
    }
    return $stmt;
}

function lastError()
{
    $errors = sqlsrv_errors();
    return $errors[0]['SQLSTATE'];
}

$conn = connect(array('CharacterSet' => 'UTF-8'));
$p = 'srvTvpJsonText' . getmypid();
$table = "{$p}Target";
$proc = "{$p}Insert";
$created = array();
try {
    foreach (array("{$p}Mixed", "{$p}_Mixed") as $type) {
        sqlsrv_free_stmt(checkedQuery($conn, "CREATE TYPE dbo.[$type] AS TABLE (id int NOT NULL, doc json NULL, label nvarchar(30) NULL)"));
        $created[] = $type;
    }
    sqlsrv_free_stmt(checkedQuery($conn, "CREATE TYPE dbo.[{$p}Plain] AS TABLE (id int NOT NULL, label nvarchar(30) NULL)"));
    $created[] = "{$p}Plain";
    sqlsrv_free_stmt(checkedQuery($conn, "CREATE TYPE dbo.[{$p}Tail] AS TABLE (id int NOT NULL, doc json NULL)"));
    $created[] = "{$p}Tail";
    sqlsrv_free_stmt(checkedQuery($conn, "CREATE TABLE [$table] (id int NOT NULL, doc json NULL, label nvarchar(30) NULL)"));
    sqlsrv_free_stmt(checkedQuery($conn, "CREATE PROCEDURE [$proc] @rows [{$p}Mixed] READONLY AS INSERT INTO [$table] SELECT id, doc, label FROM @rows"));

    $rows = array(array(1, '{"a":1}', 'one'), array(2, null, 'two'));
    foreach (array("{$p}Mixed" => 'exact-name', "{$p}_Mixed" => 'pattern-name') as $type => $label) {
        $stmt = sqlsrv_query($conn, 'SELECT COUNT(*) FROM ?', array(array(array($type => $rows), SQLSRV_PARAM_IN)));
        echo "$label populated: ", $stmt === false ? lastError() : 'ACCEPTED', "\n";
        $stmt = sqlsrv_query($conn, 'SELECT COUNT(*) FROM ?', array(array(array($type => array()), SQLSRV_PARAM_IN)));
        echo "$label empty: ", $stmt === false ? lastError() : 'ACCEPTED', "\n";
    }

    // A trailing json column is found from the catalog for populated and empty TVPs alike.
    $stmt = sqlsrv_query($conn, 'SELECT COUNT(*) FROM ?', array(array(array("{$p}Tail" => array(array(1, '{"a":1}'))), SQLSRV_PARAM_IN)));
    echo 'json last populated: ', $stmt === false ? lastError() : 'ACCEPTED', "\n";
    $stmt = sqlsrv_query($conn, 'SELECT COUNT(*) FROM ?', array(array(array("{$p}Tail" => array()), SQLSRV_PARAM_IN)));
    echo 'json last empty: ', $stmt === false ? lastError() : 'ACCEPTED', "\n";

    $tvp = array("{$p}Mixed" => $rows);
    $stmt = sqlsrv_prepare($conn, "{call [$proc](?)}", array(array(&$tvp, SQLSRV_PARAM_IN)));
    echo 'procedure: ', sqlsrv_execute($stmt) ? 'ACCEPTED' : lastError(), "\n";
    echo 'procedure again: ', sqlsrv_execute($stmt) ? 'ACCEPTED' : lastError(), "\n";
    sqlsrv_free_stmt($stmt);

    $stmt = checkedQuery($conn, "SELECT COUNT(*) FROM [$table]");
    sqlsrv_fetch($stmt);
    echo 'rows written: ', sqlsrv_get_field($stmt, 0), "\n";
    sqlsrv_free_stmt($stmt);

    $stmt = sqlsrv_query($conn, 'SELECT id, label FROM ? ORDER BY id',
        array(array(array("{$p}Plain" => array(array(2, 'b'), array(1, 'a'))), SQLSRV_PARAM_IN)));
    $result = array();
    while ($stmt !== false && ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_NUMERIC))) {
        $result[] = $row;
    }
    echo 'ordinary TVP: ', $result === array(array(1, 'a'), array(2, 'b')) ? 'ok' : lastError(), "\n";
} finally {
    sqlsrv_query($conn, "DROP PROCEDURE IF EXISTS [$proc]");
    sqlsrv_query($conn, "DROP TABLE IF EXISTS [$table]");
    foreach (array_reverse($created) as $type) {
        sqlsrv_query($conn, "DROP TYPE dbo.[$type]");
    }
    sqlsrv_close($conn);
}
?>
--EXPECT--
exact-name populated: HY004
exact-name empty: HY004
pattern-name populated: HY004
pattern-name empty: HY004
json last populated: HY004
json last empty: HY004
procedure: HY004
procedure again: HY004
rows written: 0
ordinary TVP: ok
