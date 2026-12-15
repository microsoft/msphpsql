--TEST--
SQLSRV ignores Fabric tracing warning 15806 without hiding unrelated warnings or errors
--SKIPIF--
<?php
require('skipif.inc');
require('MsSetup.inc');
sqlsrv_configure('WarningsReturnAsErrors', false);
$conn = sqlsrv_connect($server, array('Database' => $databaseName, 'UID' => $uid,
    'PWD' => $pwd, 'Driver' => $driver, 'Encrypt' => $encrypt));
if ($conn === false) {
    die(print_r(sqlsrv_errors(), true));
}
$stmt = sqlsrv_query($conn, 'SELECT message_id FROM sys.messages WHERE message_id = 15806 AND language_id = 1033');
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
$fetched = sqlsrv_fetch($stmt);
if ($fetched === false) {
    die(print_r(sqlsrv_errors(), true));
}
sqlsrv_free_stmt($stmt);
sqlsrv_close($conn);
if ($fetched === null) {
    die('skip Requires server message 15806');
}
?>
--FILE--
<?php
require('MsSetup.inc');
sqlsrv_configure('WarningsReturnAsErrors', true);
$conn = sqlsrv_connect($server, array('Database' => $databaseName, 'UID' => $uid,
    'PWD' => $pwd, 'Driver' => $driver, 'Encrypt' => $encrypt));
if ($conn === false) {
    die(print_r(sqlsrv_errors(), true));
}

$info = "RAISERROR(15806, 10, 1, N'statement', N'hash', N'request');";
$stmt = sqlsrv_query($conn, 'CREATE TABLE #sqlsrv_1701 (id int)');
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
sqlsrv_free_stmt($stmt);
$stmt = sqlsrv_query($conn, "SET NOCOUNT ON; INSERT INTO #sqlsrv_1701 VALUES (1), (2); " . $info);
if ($stmt === false) {
    die("Successful insert returned false\n" . print_r(sqlsrv_errors(), true));
}
sqlsrv_free_stmt($stmt);
$stmt = sqlsrv_query($conn, 'SELECT COUNT(*) FROM #sqlsrv_1701');
$row = $stmt === false ? false : sqlsrv_fetch_array($stmt, SQLSRV_FETCH_NUMERIC);
if (!$row || $row[0] !== 2) {
    die("Incorrect inserted-row count\n");
}
sqlsrv_free_stmt($stmt);
echo "Successful insert returned a resource and stored exactly two rows\n";

foreach (array(false, true) as $prepared) {
    $stmt = $prepared ? sqlsrv_prepare($conn, $info) : sqlsrv_query($conn, $info);
    if ($stmt === false || ($prepared && !sqlsrv_execute($stmt))) {
        die("Tracing information caused failure\n" . print_r(sqlsrv_errors(), true));
    }
    $errors = sqlsrv_errors(SQLSRV_ERR_ERRORS);
    $warnings = sqlsrv_errors(SQLSRV_ERR_WARNINGS);
    if ($errors !== null || !$warnings) {
        die("Tracing diagnostic classification is incorrect\n");
    }
    foreach ($warnings as $warning) {
        if ($warning['SQLSTATE'] !== '01000' || $warning['code'] !== 15806) {
            die("Unexpected tracing diagnostic\n");
        }
    }
    sqlsrv_free_stmt($stmt);
}
echo "Direct and prepared tracing warnings preserved\n";

$other = "RAISERROR(N'Unrelated warning', 10, 1);";
function expectFailure($conn, $sql, $state, $code)
{
    $stmt = sqlsrv_query($conn, $sql);
    $result = $stmt === false ? false : true;
    do {
        $errors = sqlsrv_errors(SQLSRV_ERR_ERRORS);
        if ($result === false) {
            foreach ($errors ?? array() as $error) {
                if ($error['SQLSTATE'] === $state && $error['code'] === $code) {
                    if ($stmt !== false) {
                        sqlsrv_free_stmt($stmt);
                    }
                    return;
                }
            }
            die("Expected failure diagnostic missing\n" . print_r($errors, true));
        }
        // ODBC may defer a later batch diagnostic until SQLMoreResults.
        $result = sqlsrv_next_result($stmt);
    } while ($result !== null);
    sqlsrv_free_stmt($stmt);
    die("An unrelated warning or actual error was ignored\n");
}
foreach (array($other, $info . $other, $other . $info) as $sql) {
    expectFailure($conn, $sql, '01000', 50000);
}
echo "Unrelated and mixed warnings still fail\n";

// The same native number must not be ignored when ODBC reports an actual error.
foreach (array(true, false) as $warningsAsErrors) {
    sqlsrv_configure('WarningsReturnAsErrors', $warningsAsErrors);
    expectFailure($conn, "RAISERROR(15806, 16, 1, N'statement', N'hash', N'request');", '42000', 15806);
    foreach (array($info . "RAISERROR(N'Real error', 16, 1);",
        "RAISERROR(N'Real error', 16, 1);" . $info) as $sql) {
        expectFailure($conn, $sql, '42000', 50000);
    }
}
echo "Actual errors still fail with either warning policy\n";
sqlsrv_configure('WarningsReturnAsErrors', true);
sqlsrv_close($conn);
?>
--EXPECT--
Successful insert returned a resource and stored exactly two rows
Direct and prepared tracing warnings preserved
Unrelated and mixed warnings still fail
Actual errors still fail with either warning policy
