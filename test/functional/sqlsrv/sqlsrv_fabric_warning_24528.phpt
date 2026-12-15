--TEST--
SQLSRV preserves Fabric tracing warning 24528 as a warning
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
$stmt = sqlsrv_query($conn, 'SELECT message_id FROM sys.messages WHERE message_id = 24528 AND language_id = 1033');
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
    die('skip Requires server message 24528');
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
$stmt = sqlsrv_query($conn, "RAISERROR(24528, 10, 1, N'statement');");
$errors = sqlsrv_errors(SQLSRV_ERR_ERRORS);
$warnings = sqlsrv_errors(SQLSRV_ERR_WARNINGS);
if ($stmt === false || $errors !== null || !$warnings) {
    die("Tracing information caused failure\n" . print_r(array($errors, $warnings), true));
}
foreach ($warnings as $warning) {
    if ($warning['SQLSTATE'] !== '01000' || $warning['code'] !== 24528) {
        die("Unexpected tracing diagnostic\n");
    }
}
sqlsrv_free_stmt($stmt);
sqlsrv_close($conn);
echo "Tracing warning 24528 preserved\n";
?>
--EXPECT--
Tracing warning 24528 preserved
