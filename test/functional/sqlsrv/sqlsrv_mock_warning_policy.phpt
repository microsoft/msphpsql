--TEST--
SQLSRV classifies exact Fabric warnings and preserves mixed diagnostic errors without Fabric credentials
--SKIPIF--
<?php
require('skipif.inc');
require('mock_tds_helper.inc');
if (find_python() === null) {
    die('skip Requires Python for the mock TDS server');
}
?>
--FILE--
<?php
require('mock_tds_helper.inc');
$mock = start_mock_tds_server(array('--warning-tests', '--no-tls'));
$conn = false;
try {
    $options = array(
        // Only synthetic credentials on the loopback mock; no TLS fixture is needed.
        'UID' => 'mock', 'PWD' => 'mock', 'Database' => 'master',
        'Encrypt' => false,
        'MultipleActiveResultSets' => false, 'ConnectionPooling' => false,
        'LoginTimeout' => 5);
    if (getenv('MSSQL_DRIVER_NAME')) {
        $options['Driver'] = getenv('MSSQL_DRIVER_NAME');
    }
    $conn = sqlsrv_connect("127.0.0.1,{$mock['port']}", $options);
    if ($conn === false) {
        throw new Exception(print_r(sqlsrv_errors(), true));
    }
    foreach (array(true, false) as $warningsAsErrors) {
        sqlsrv_configure('WarningsReturnAsErrors', $warningsAsErrors);
        foreach (array(
            '24528' => array(24528),
            '15806' => array(15806),
            'both' => array(15806, 24528),
            'unknown' => array(50000),
            'info_unknown' => array(15806, 50000),
            'unknown_info' => array(50000, 24528),
            'error_15806' => array(15806),
            'error_24528' => array(24528),
            'info_error' => array(15806, 50000),
            'error_info' => array(50000, 24528)) as $name => $numbers) {
            $actualError = strpos($name, 'error') !== false;
            $errorCode = $name === 'error_15806' ? 15806 : ($name === 'error_24528' ? 24528 : 50000);
            $promotedWarning = $warningsAsErrors && in_array(50000, $numbers, true);
            $shouldFail = $actualError || $promotedWarning;
            $stmt = sqlsrv_query($conn, "SELECT 'sqlsrv_warning_$name'");
            $errors = sqlsrv_errors(SQLSRV_ERR_ERRORS) ?? array();
            $warnings = sqlsrv_errors(SQLSRV_ERR_WARNINGS) ?? array();
            $all = array_merge($errors, $warnings);
            if (($stmt === false) !== $shouldFail || count($all) !== count($numbers)) {
                throw new Exception("Incorrect outcome or lost diagnostic: $name\n" . print_r($all, true));
            }
            $observed = array_column($all, 'code');
            sort($observed);
            sort($numbers);
            if ($observed !== $numbers) {
                throw new Exception("Diagnostic native codes changed: $name");
            }
            foreach ($all as $diagnostic) {
                $expectedState = $actualError && $diagnostic['code'] === $errorCode ? '42000' : '01000';
                if ($diagnostic['SQLSTATE'] !== $expectedState) {
                    throw new Exception("Unexpected SQLSTATE: $name");
                }
            }
            $actualErrorFound = false;
            foreach ($errors as $error) {
                if (!$actualError && $error['code'] !== 50000) {
                    throw new Exception("Tracing warning promoted: $name");
                }
                $actualErrorFound = $actualErrorFound
                    || ($error['code'] === $errorCode && $error['SQLSTATE'] === '42000');
            }
            if ($actualError && !$actualErrorFound) {
                throw new Exception("Actual error missing from error collection: $name");
            }
            if ($shouldFail === (count($errors) === 0)) {
                throw new Exception("Incorrect error collection: $name");
            }
            if ($stmt !== false) {
                sqlsrv_free_stmt($stmt);
            }
        }
    }
    echo "Both tracing codes, unknown warnings and mixed genuine errors classified correctly\n";
} finally {
    if ($conn !== false) {
        sqlsrv_close($conn);
    }
    stop_mock_tds_server($mock);
}
?>
--EXPECT--
Both tracing codes, unknown warnings and mixed genuine errors classified correctly
