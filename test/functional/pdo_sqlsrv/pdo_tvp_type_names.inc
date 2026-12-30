<?php
// Sends filled and empty TVPs whose type and schema names start with $p, in a new database whose code page
// (1252) cannot represent non-ASCII names. '_' must not match the lookalike type, and the schema-qualified
// type has an extra column so that the wrong type's metadata fails. $more runs further cases in that database.
function runTvpTypeNameCases($conn, $p, $db, $more = null)
{
    $conn->exec("CREATE DATABASE [$db] COLLATE Latin1_General_100_CI_AS");
    $conn->exec("USE [$db]");
    $conn->exec("CREATE SCHEMA [{$p}s]");
    $conn->exec("CREATE TYPE dbo.[{$p}_T] AS TABLE (id int, label nvarchar(10))");
    $conn->exec("CREATE TYPE dbo.[{$p}XT] AS TABLE (a int, b int, c int)");
    $conn->exec("CREATE TYPE [{$p}s].[{$p}_T] AS TABLE (id int, label nvarchar(10), extra int)");
    $cases = array('type' => array("{$p}_T" => array(array(1, 'one'))), 'type and schema' => array("{$p}_T" => array(array(2, 'two', 3)), "{$p}s"),
        'empty type' => array("{$p}_T" => array()), 'empty type and schema' => array("{$p}_T" => array(), "{$p}s"));
    foreach ($cases as $name => $tvp) {
        try {
            $stmt = $conn->prepare('SELECT COUNT(*), MAX(label) FROM ?');
            $stmt->bindParam(1, $tvp, PDO::PARAM_LOB);
            $stmt->execute();
            echo "$name: " . json_encode($stmt->fetch(PDO::FETCH_NUM)) . "\n";
        } catch (PDOException $e) {
            echo "$name: {$e->getMessage()}\n";
        }
    }
    unset($stmt);
    if ($more) {
        $more($conn, $p);
    }
    $conn->exec('USE master');
    $conn->exec("DROP DATABASE [$db]");
}
