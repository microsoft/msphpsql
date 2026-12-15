--TEST--
GitHub #1701 - successful Fabric Warehouse statements do not fail on tracing information
--DESCRIPTION--
Requires MSSQL_FABRIC_WAREHOUSE_SERVER, MSSQL_FABRIC_WAREHOUSE_DATABASE and
MSSQL_FABRIC_WAREHOUSE_ACCESS_TOKEN (an unencoded ASCII Entra access token).
The principal must be allowed to create and drop tables in dbo.
Set MSSQL_FABRIC_WAREHOUSE_REQUIRED=1 in a dedicated release/service-validation
job to reject missing prerequisites instead of silently skipping coverage.
--SKIPIF--
<?php
$required = getenv('MSSQL_FABRIC_WAREHOUSE_REQUIRED') === '1';
$configured = false;
$missing = array();
foreach (array('SERVER', 'DATABASE', 'ACCESS_TOKEN') as $setting) {
    if (!getenv('MSSQL_FABRIC_WAREHOUSE_' . $setting)) {
        $missing[] = $setting;
    } else {
        $configured = true;
    }
}
if ($missing) {
    die(($required || $configured ? 'Missing required Warehouse settings: ' : 'skip Optional Warehouse settings not configured: ')
        . implode(', ', $missing));
}
if (!extension_loaded('sqlsrv')) {
    die('Required SQLSRV extension is not loaded');
}
?>
--FILE--
<?php
sqlsrv_configure('WarningsReturnAsErrors', true);
$token = getenv('MSSQL_FABRIC_WAREHOUSE_ACCESS_TOKEN');
$conn = sqlsrv_connect(getenv('MSSQL_FABRIC_WAREHOUSE_SERVER'), array(
    'Database' => getenv('MSSQL_FABRIC_WAREHOUSE_DATABASE'),
    'AccessToken' => implode("\0", str_split($token)) . "\0",
    'MultipleActiveResultSets' => false,
    'Encrypt' => true));
if ($conn === false) {
    die(print_r(sqlsrv_errors(), true));
}
$table = 'dbo.sqlsrv_1701_' . bin2hex(random_bytes(8));
$created = false;
$stmt = null;
function checkDiagnostics()
{
    $errors = sqlsrv_errors(SQLSRV_ERR_ERRORS);
    if ($errors !== null) {
        throw new Exception(print_r($errors, true));
    }
}

function warehouseQuery($conn, $sql)
{
    $stmt = sqlsrv_query($conn, $sql);
    checkDiagnostics();
    if ($stmt === false) {
        throw new Exception('Successful Warehouse statement returned false');
    }
    return $stmt;
}

function finishStatement($stmt)
{
    do {
        $next = sqlsrv_next_result($stmt);
        checkDiagnostics();
        if ($next === false) {
            throw new Exception('Warehouse result processing failed');
        }
    } while ($next !== null);
    sqlsrv_free_stmt($stmt);
}

try {
    $created = true;
    $stmt = warehouseQuery($conn, "CREATE TABLE $table (id int)");
    finishStatement($stmt);
    $stmt = warehouseQuery($conn, "INSERT INTO $table VALUES (1), (2)");
    if (sqlsrv_rows_affected($stmt) !== 2) {
        throw new Exception('Incorrect affected-row count');
    }
    finishStatement($stmt);
    $stmt = warehouseQuery($conn, "SELECT COUNT(*) FROM $table");
    $row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_NUMERIC);
    checkDiagnostics();
    if (!$row || (int) $row[0] !== 2) {
        throw new Exception('Expected exactly two inserted rows');
    }
    finishStatement($stmt);
    $stmt = warehouseQuery($conn, "DROP TABLE $table");
    $created = false;
    finishStatement($stmt);
    echo "Warehouse statements and result processing succeeded with warnings-as-errors enabled\n";
} finally {
    if (is_resource($stmt) && !sqlsrv_free_stmt($stmt)) {
        echo "Statement cleanup failed\n", print_r(sqlsrv_errors(), true);
    }
    if ($created) {
        sqlsrv_configure('WarningsReturnAsErrors', false);
        $stmt = sqlsrv_query($conn, "DROP TABLE IF EXISTS $table");
        if ($stmt === false) {
            echo "Cleanup failed\n", print_r(sqlsrv_errors(), true);
        } else {
            sqlsrv_free_stmt($stmt);
        }
    }
    sqlsrv_close($conn);
}
?>
--EXPECT--
Warehouse statements and result processing succeeded with warnings-as-errors enabled
