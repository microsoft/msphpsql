--TEST--
PDO_SQLSRV publishes native JSON outputs on the first execution with streamed input and no pending results
--SKIPIF--
<?php $jsonRequirement = 'native'; require('skipif_json.inc'); ?>
--FILE--
<?php
require_once('MsCommon_mid-refactor.inc');

$conn = connect('', array(), PDO::ERRMODE_EXCEPTION, true);
$proc = 'pdo_json_output_param_streamed';
dropProc($conn, $proc);
try {
    $conn->exec("CREATE PROCEDURE $proc @s varbinary(max), @j json OUTPUT AS BEGIN SET NOCOUNT ON;
        SET @j = CONCAT(N'[', DATALENGTH(@s), N']'); END");
    $stmt = $conn->prepare("{CALL $proc (?, ?)}");
    $json = array(PDO::SQLSRV_PARAM_DECLARED_STR_TYPE => PDO::SQLSRV_PARAM_DECLARED_STR_TYPE_JSON,
        PDO::SQLSRV_PARAM_DECLARED_STR_LENGTH => PDO::SQLSRV_PARAM_DECLARED_STR_LENGTH_MAX);
    $input = null;
    $output = 'old';
    $stmt->bindParam(1, $input, PDO::PARAM_LOB, 0, PDO::SQLSRV_ENCODING_BINARY);
    $stmt->bindParam(2, $output, PDO::PARAM_STR, 16, $json);
    foreach (array(10240, 20480) as $size) {
        $input = fopen('data://text/plain,' . str_repeat('x', $size), 'r');
        try {
            $output = 'old';
            $stmt->execute();
            var_dump($output === "[$size]");
        } finally {
            fclose($input);
        }
    }
} finally {
    unset($stmt);
    dropProc($conn, $proc);
}
?>
--EXPECT--
bool(true)
bool(true)
