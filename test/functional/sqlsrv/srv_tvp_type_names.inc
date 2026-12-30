<?php
// Sends filled and empty TVPs whose type and schema names start with $p, in a new database whose code page
// (1252) cannot represent non-ASCII names. '_' must not match the lookalike type, and the schema-qualified
// type has an extra column so that the wrong type's metadata fails.
function runTvpTypeNameCases($conn, $p, $db)
{
    $ddl = array("CREATE DATABASE [$db] COLLATE Latin1_General_100_CI_AS", "USE [$db]", "CREATE SCHEMA [{$p}s]",
        "CREATE TYPE dbo.[{$p}_T] AS TABLE (id int, label nvarchar(10))", "CREATE TYPE dbo.[{$p}XT] AS TABLE (a int, b int, c int)",
        "CREATE TYPE [{$p}s].[{$p}_T] AS TABLE (id int, label nvarchar(10), extra int)");
    foreach ($ddl as $sql) {
        sqlsrv_query($conn, $sql) or die(print_r(sqlsrv_errors(), true));
    }
    $cases = array('type' => array("{$p}_T" => array(array(1, 'one'))), 'type and schema' => array("{$p}_T" => array(array(2, 'two', 3)), "{$p}s"),
        'empty type' => array("{$p}_T" => array()), 'empty type and schema' => array("{$p}_T" => array(), "{$p}s"));
    foreach ($cases as $name => $tvp) {
        $stmt = sqlsrv_query($conn, 'SELECT COUNT(*), MAX(label) FROM ?', array(array($tvp)));
        echo "$name: " . json_encode($stmt ? sqlsrv_fetch_array($stmt, SQLSRV_FETCH_NUMERIC) : sqlsrv_errors()[0]['message']) . "\n";
    }
    sqlsrv_query($conn, 'USE master');
    sqlsrv_query($conn, "DROP DATABASE [$db]");
}
