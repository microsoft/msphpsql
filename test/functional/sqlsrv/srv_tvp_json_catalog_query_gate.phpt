--TEST--
SQLSRV TVPs without json columns send no catalog queries beyond schema resolution
--DESCRIPTION--
SQL Server's exact-name table type catalog omits json columns. An unqualified type name
is resolved with one sys.table_types query, which also lists the type's columns, so json
columns there need no further query. A schema-qualified type is listed only when the
described columns cannot account for the TVP. An Extended Events session filtered on the
test connection counts the sys.table_types queries per scenario. Types without json match
the driver before json support: one per execution with an unqualified name and none with
a schema, except a schema-qualified empty TVP, which has no row to show its width.
Metadata lookups are counted as a positive control. Every catalog query must declare its
identifiers as nvarchar, so names outside the database code page resolve. The outcome of
the json executions depends on the ODBC driver and is not checked here.
--SKIPIF--
<?php
$jsonRequirement = 'server';
require('skipif_json.inc');
$conn = connect(array(), false);
$stmt = sqlsrv_query($conn, "SELECT HAS_PERMS_BY_NAME(NULL, NULL, 'ALTER ANY EVENT SESSION'), HAS_PERMS_BY_NAME(NULL, NULL, 'VIEW SERVER STATE')");
if ($stmt === false || !sqlsrv_fetch($stmt) || sqlsrv_get_field($stmt, 0) != 1 || sqlsrv_get_field($stmt, 1) != 1) {
    die("skip Extended Events need ALTER ANY EVENT SESSION and VIEW SERVER STATE.");
}
$name = 'srvTvpGateSkipif' . getmypid() . bin2hex(random_bytes(3));
$created = sqlsrv_query($conn, "CREATE EVENT SESSION [$name] ON SERVER ADD EVENT sqlserver.sql_batch_completed ADD TARGET package0.ring_buffer");
if ($created !== false) {
    sqlsrv_query($conn, "DROP EVENT SESSION [$name] ON SERVER");
}
if ($created === false) {
    die("skip Server-scoped Extended Events sessions cannot be created.");
}
?>
--FILE--
<?php
require_once('MsCommon.inc');

function checkedQuery($conn, $sql, $params = array())
{
    $stmt = sqlsrv_query($conn, $sql, $params);
    if ($stmt === false) {
        throw new RuntimeException(print_r(sqlsrv_errors(), true));
    }
    return $stmt;
}

// Runs a TVP statement; failures are acceptable because only the statements sent are counted.
function runTvp($conn, $sql, $tvp, $executions = 1)
{
    $stmt = sqlsrv_prepare($conn, $sql, array(array(&$tvp, SQLSRV_PARAM_IN)));
    for ($i = 0; $stmt !== false && $i < $executions; $i++) {
        if (sqlsrv_execute($stmt)) {
            while (sqlsrv_next_result($stmt)) {
            }
        }
    }
    if ($stmt !== false) {
        sqlsrv_free_stmt($stmt);
    }
}

// Returns the traced statement texts in event order.
function events($observer, $session)
{
    $stmt = checkedQuery($observer, "SELECT CAST(t.target_data AS nvarchar(max)) FROM sys.dm_xe_session_targets t
        JOIN sys.dm_xe_sessions s ON s.address = t.event_session_address WHERE s.name = ?", array($session));
    $data = sqlsrv_fetch($stmt) ? sqlsrv_get_field($stmt, 0, SQLSRV_PHPTYPE_STRING('UTF-8')) : null;
    sqlsrv_free_stmt($stmt);
    $xml = $data ? simplexml_load_string($data) : false;
    if ($xml === false) {
        return array();
    }
    $texts = array();
    foreach ($xml->event as $event) {
        $text = '';
        foreach ($event->data as $field) {
            if (in_array((string)$field['name'], array('statement', 'batch_text', 'object_name'))) {
                $text .= ' ' . (string)$field->value;
            }
        }
        $texts[] = array((string)$event['timestamp'], $text);
    }
    usort($texts, function ($a, $b) { return strcmp($a[0], $b[0]); });
    return array_column($texts, 1);
}

$conn = connect(array('CharacterSet' => 'UTF-8'));
$observer = connect();
$p = 'srvTvpGate' . getmypid() . bin2hex(random_bytes(3));
$session = "{$p}Trace";
$stmt = checkedQuery($conn, 'SELECT @@SPID');
sqlsrv_fetch($stmt);
$spid = (int)sqlsrv_get_field($stmt, 0);
sqlsrv_free_stmt($stmt);

$types = array(
    "{$p}Plain" => '(id int NOT NULL, label nvarchar(30) NULL)',
    "{$p}_Json" => '(id int NOT NULL, doc json NULL, label nvarchar(30) NULL)',
    "{$p}Middle" => '(id int NOT NULL, doc json NULL, label nvarchar(30) NULL)',
    "{$p}First" => '(doc json NULL, id int NOT NULL)',
    "{$p}Last" => '(id int NOT NULL, doc json NULL)',
);
$created = array();
try {
    foreach ($types as $type => $columns) {
        sqlsrv_free_stmt(checkedQuery($conn, "CREATE TYPE dbo.[$type] AS TABLE $columns"));
        $created[] = $type;
    }
    sqlsrv_free_stmt(checkedQuery($conn, "CREATE PROCEDURE [{$p}Proc] @rows [{$p}Plain] READONLY AS SELECT COUNT(*) FROM @rows"));

    sqlsrv_free_stmt(checkedQuery($observer, "CREATE EVENT SESSION [$session] ON SERVER
        ADD EVENT sqlserver.rpc_completed (WHERE sqlserver.session_id = $spid),
        ADD EVENT sqlserver.sql_batch_completed (WHERE sqlserver.session_id = $spid)
        ADD TARGET package0.ring_buffer WITH (MAX_DISPATCH_LATENCY = 1 SECONDS)"));
    sqlsrv_free_stmt(checkedQuery($observer, "ALTER EVENT SESSION [$session] ON SERVER STATE = START"));

    $plainRows = array(array(1, 'one'), array(2, 'two'));
    $json = '{"a":1}';
    // Each scenario: type name, schema or null, rows, executions, statement.
    $scenarios = array(
        'plain direct query' => array("{$p}Plain", null, $plainRows, 1, 'SELECT COUNT(*) FROM ?'),
        'plain with schema' => array("{$p}Plain", 'dbo', $plainRows, 1, 'SELECT COUNT(*) FROM ?'),
        'plain procedure' => array("{$p}Plain", null, $plainRows, 1, "{call [{$p}Proc](?)}"),
        'plain empty' => array("{$p}Plain", null, array(), 1, 'SELECT COUNT(*) FROM ?'),
        'plain empty with schema' => array("{$p}Plain", 'dbo', array(), 1, 'SELECT COUNT(*) FROM ?'),
        'plain three executions' => array("{$p}Plain", null, $plainRows, 3, 'SELECT COUNT(*) FROM ?'),
        'json pattern name' => array("{$p}_Json", null, array(array(1, $json, 'x')), 1, 'SELECT COUNT(*) FROM ?'),
        'json middle' => array("{$p}Middle", null, array(array(1, $json, 'x')), 1, 'SELECT COUNT(*) FROM ?'),
        'json first' => array("{$p}First", null, array(array($json, 1)), 1, 'SELECT COUNT(*) FROM ?'),
        'json last' => array("{$p}Last", null, array(array(1, $json)), 1, 'SELECT COUNT(*) FROM ?'),
        'json middle with schema' => array("{$p}Middle", 'dbo', array(array(1, $json, 'x')), 1, 'SELECT COUNT(*) FROM ?'),
        'json last empty' => array("{$p}Last", null, array(), 1, 'SELECT COUNT(*) FROM ?'),
    );
    $index = 0;
    foreach ($scenarios as $s) {
        $tvp = array($s[0] => $s[2]);
        if ($s[1] !== null) {
            $tvp[] = $s[1];
        }
        runTvp($conn, $s[4], $tvp, $s[3]);
        sqlsrv_free_stmt(checkedQuery($conn, "SELECT 'xe_marker_" . $index++ . "'"));
    }

    $last = 'xe_marker_' . ($index - 1);
    $texts = array();
    for ($wait = 0; $wait < 60; $wait++) {
        $texts = events($observer, $session);
        if ($texts && strpos(end($texts), $last) !== false) {
            break;
        }
        usleep(500000);
    }

    $segment = 0;
    $counts = array_fill(0, $index, array(0, 0));
    $nonUnicode = array();
    foreach ($texts as $text) {
        if (preg_match('/xe_marker_(\d+)/', $text, $m)) {
            $segment = $m[1] + 1;
            continue;
        }
        if ($segment >= $index) {
            continue;
        }
        if (stripos($text, 'sys.table_types') !== false) {
            $counts[$segment][0]++;
            // Both identifiers are sent as Unicode so names outside the database code page resolve.
            if (!preg_match("/N'(@P1 [^']*)'/", $text, $declared) ||
                preg_replace('/@P\d+ nvarchar\(\d+\)(,|$)/', '', $declared[1]) !== '') {
                $nonUnicode[] = isset($declared[1]) ? $declared[1] : 'undeclared';
            }
        }
        if (stripos($text, 'sp_table_type_columns') !== false) {
            $counts[$segment][1]++;
        }
    }
    foreach (array_keys($scenarios) as $i => $label) {
        echo "$label: sys.table_types queries {$counts[$i][0]}, metadata lookups ", $counts[$i][1] > 0 ? $counts[$i][1] : 'MISSING', "\n";
    }
    echo 'catalog identifiers not bound as nvarchar: ', $nonUnicode ? implode('; ', array_unique($nonUnicode)) : 'none', "\n";
} finally {
    sqlsrv_query($observer, "IF EXISTS (SELECT 1 FROM sys.dm_xe_sessions WHERE name = '$session') ALTER EVENT SESSION [$session] ON SERVER STATE = STOP");
    sqlsrv_query($observer, "IF EXISTS (SELECT 1 FROM sys.server_event_sessions WHERE name = '$session') DROP EVENT SESSION [$session] ON SERVER");
    sqlsrv_query($conn, "DROP PROCEDURE IF EXISTS [{$p}Proc]");
    foreach (array_reverse($created) as $type) {
        sqlsrv_query($conn, "DROP TYPE dbo.[$type]");
    }
    sqlsrv_close($observer);
    sqlsrv_close($conn);
}
?>
--EXPECT--
plain direct query: sys.table_types queries 1, metadata lookups 1
plain with schema: sys.table_types queries 0, metadata lookups 1
plain procedure: sys.table_types queries 1, metadata lookups 1
plain empty: sys.table_types queries 1, metadata lookups 1
plain empty with schema: sys.table_types queries 1, metadata lookups 1
plain three executions: sys.table_types queries 3, metadata lookups 3
json pattern name: sys.table_types queries 1, metadata lookups 1
json middle: sys.table_types queries 1, metadata lookups 1
json first: sys.table_types queries 1, metadata lookups 1
json last: sys.table_types queries 1, metadata lookups 1
json middle with schema: sys.table_types queries 1, metadata lookups 1
json last empty: sys.table_types queries 1, metadata lookups 1
catalog identifiers not bound as nvarchar: none
