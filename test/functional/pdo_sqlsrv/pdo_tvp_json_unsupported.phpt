--TEST--
PDO_SQLSRV table-valued parameters with json columns fail cleanly when the ODBC driver lacks the json type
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

function attempt(PDOStatement $stmt)
{
    try {
        $stmt->execute();
        return 'ACCEPTED';
    } catch (PDOException $e) {
        return $e->errorInfo[0];
    }
}

$conn = connect();
$conn->setAttribute(PDO::SQLSRV_ATTR_FETCHES_NUMERIC_TYPE, true);
$p = 'pdoTvpJsonText' . getmypid();
$table = "{$p}Target";
$proc = "{$p}Insert";
$created = array();
try {
    foreach (array("{$p}Mixed", "{$p}_Mixed") as $type) {
        $conn->exec("CREATE TYPE dbo.[$type] AS TABLE (id int NOT NULL, doc json NULL, label nvarchar(30) NULL)");
        $created[] = $type;
    }
    $conn->exec("CREATE TYPE dbo.[{$p}Plain] AS TABLE (id int NOT NULL, label nvarchar(30) NULL)");
    $created[] = "{$p}Plain";
    $conn->exec("CREATE TYPE dbo.[{$p}Tail] AS TABLE (id int NOT NULL, doc json NULL)");
    $created[] = "{$p}Tail";
    $conn->exec("CREATE TABLE [$table] (id int NOT NULL, doc json NULL, label nvarchar(30) NULL)");
    $conn->exec("CREATE PROCEDURE [$proc] @rows [{$p}Mixed] READONLY AS INSERT INTO [$table] SELECT id, doc, label FROM @rows");

    $rows = array(array(1, '{"a":1}', 'one'), array(2, null, 'two'));
    foreach (array("{$p}Mixed" => 'exact-name', "{$p}_Mixed" => 'pattern-name') as $type => $label) {
        foreach (array('populated' => $rows, 'empty' => array()) as $kind => $data) {
            $tvp = array($type => $data);
            $stmt = $conn->prepare('SELECT COUNT(*) FROM ?');
            $stmt->bindParam(1, $tvp, PDO::PARAM_LOB);
            echo "$label $kind: ", attempt($stmt), "\n";
        }
    }

    // A trailing json column is found from the catalog for populated and empty TVPs alike.
    foreach (array('populated' => array(array(1, '{"a":1}')), 'empty' => array()) as $kind => $data) {
        $tvp = array("{$p}Tail" => $data);
        $stmt = $conn->prepare('SELECT COUNT(*) FROM ?');
        $stmt->bindParam(1, $tvp, PDO::PARAM_LOB);
        echo "json last $kind: ", attempt($stmt), "\n";
    }

    $tvp = array("{$p}Mixed" => $rows);
    $stmt = $conn->prepare("{call [$proc](?)}");
    $stmt->bindParam(1, $tvp, PDO::PARAM_LOB);
    echo 'procedure: ', attempt($stmt), "\n";
    echo 'procedure again: ', attempt($stmt), "\n";
    unset($stmt);

    echo 'rows written: ', $conn->query("SELECT COUNT(*) FROM [$table]")->fetchColumn(), "\n";

    $tvp = array("{$p}Plain" => array(array(2, 'b'), array(1, 'a')));
    $stmt = $conn->prepare('SELECT id, label FROM ? ORDER BY id');
    $stmt->bindParam(1, $tvp, PDO::PARAM_LOB);
    $stmt->execute();
    echo 'ordinary TVP: ', $stmt->fetchAll(PDO::FETCH_NUM) === array(array(1, 'a'), array(2, 'b')) ? 'ok' : 'mismatch', "\n";
    unset($stmt);
} finally {
    $conn->exec("DROP PROCEDURE IF EXISTS [$proc]");
    $conn->exec("DROP TABLE IF EXISTS [$table]");
    foreach (array_reverse($created) as $type) {
        $conn->exec("DROP TYPE dbo.[$type]");
    }
    unset($conn);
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
