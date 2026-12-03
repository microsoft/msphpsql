--TEST--
SQLSRV preserves Encrypt modes and never downgrades strict or mandatory to no
--SKIPIF--
<?php
require('skipif.inc');
require('MsSetup.inc');
$options = array('Database' => $databaseName, 'UID' => $uid, 'PWD' => $pwd,
    'Driver' => $driver, 'Encrypt' => 'yes', 'TrustServerCertificate' => true);
$conn = sqlsrv_connect($server, $options);
if ($conn === false) {
    die('skip Requires a working encrypted connection');
}
$info = sqlsrv_client_info($conn);
if ((int) $info['DriverVer'] < 18) {
    sqlsrv_close($conn);
    die('skip Requires ODBC Driver 18 or later');
}
$stmt = sqlsrv_query($conn, "SELECT encrypt_option FROM sys.dm_exec_connections WHERE session_id = @@SPID");
if ($stmt === false) {
    sqlsrv_close($conn);
    die('skip Requires access to sys.dm_exec_connections');
}
$row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC);
sqlsrv_free_stmt($stmt);
sqlsrv_close($conn);
if (!$row || $row['encrypt_option'] !== 'TRUE') {
    die('skip Requires a transport reporting encrypted connections');
}
?>
--FILE--
<?php
require('MsSetup.inc');
$options = array('Database' => $databaseName, 'UID' => $uid, 'PWD' => $pwd,
    'Driver' => $driver, 'TrustServerCertificate' => true, 'ConnectionPooling' => false);

function encryptionFor($value, $reference = false)
{
    global $server, $options;
    $encryptOption = array('Encrypt' => $value);
    if ($reference) {
        $encryptOption['Encrypt'] = &$value;
    }
    $conn = sqlsrv_connect($server, $encryptOption + $options);
    if ($conn === false) {
        die("Connection failed\n");
    }
    $stmt = sqlsrv_query($conn, 'SELECT encrypt_option FROM sys.dm_exec_connections WHERE session_id = @@SPID');
    if ($stmt === false) {
        sqlsrv_close($conn);
        die("Encryption query failed\n");
    }
    $row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC);
    sqlsrv_free_stmt($stmt);
    sqlsrv_close($conn);
    if (!$row) {
        die("Encryption result missing\n");
    }
    return $row['encrypt_option'];
}

foreach (array(true, 1, '1', 'true', 'YeS', 'mandatory', 'MaNdAtOrY') as $value) {
    if (encryptionFor($value) !== 'TRUE'
        || (is_string($value) && encryptionFor($value, true) !== 'TRUE')) {
        die("Encryption was downgraded\n");
    }
}
echo "Required encryption preserved\n";

// Servers can force encryption even when the client requests no or optional.
$baseline = encryptionFor('no');
foreach (array(false, 0, '0', 'false', 'No', 'optional', 'OpTiOnAl') as $value) {
    if (encryptionFor($value) !== $baseline
        || (is_string($value) && encryptionFor($value, true) !== $baseline)) {
        die("Optional encryption changed\n");
    }
}
echo "Optional encryption preserved\n";

// Strict requires both TDS 8.0 support and a trusted server certificate.
function verifyStrictEncrypt($encryptOption)
{
    global $server, $options;
    $conn = sqlsrv_connect($server, $encryptOption + array(
        'TrustServerCertificate' => false, 'LoginTimeout' => 5) + $options);
    $errors = sqlsrv_errors(SQLSRV_ERR_ERRORS);
    if ($conn !== false) {
        $stmt = sqlsrv_query($conn, 'SELECT encrypt_option, protocol_version FROM sys.dm_exec_connections WHERE session_id = @@SPID');
        $row = $stmt === false ? null : sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC);
        if ($stmt !== false) {
            sqlsrv_free_stmt($stmt);
        }
        sqlsrv_close($conn);
        if (!$row || $row['encrypt_option'] !== 'TRUE' || $row['protocol_version'] !== 0x08000000) {
            die("Strict encryption was downgraded\n");
        }
    }
    elseif (($errors[0]['SQLSTATE'] ?? '') !== '08001') {
        die("Unexpected strict encryption diagnostic\n");
    }
}
foreach (array('strict', 'StRiCt') as $value) {
    verifyStrictEncrypt(array('Encrypt' => $value));
    verifyStrictEncrypt(array('Encrypt' => &$value));
}
echo "Strict encryption cannot silently downgrade\n";
?>
--EXPECT--
Required encryption preserved
Optional encryption preserved
Strict encryption cannot silently downgrade
