--TEST--
PDO_SQLSRV JSON INOUT inherits the connection's system encoding
--SKIPIF--
<?php
if (PHP_OS_FAMILY !== 'Linux' || !setlocale(LC_CTYPE, 'zh_CN.GBK')) {
    die("skip requires the zh_CN.GBK locale on Linux");
}
$jsonRequirement = 'native';
require('skipif_json.inc');
?>
--FILE--
<?php
setlocale(LC_CTYPE, 'zh_CN.GBK');
require_once('MsCommon_mid-refactor.inc');

$conn = connect('', array(), PDO::ERRMODE_EXCEPTION, true);
$conn->setAttribute(PDO::SQLSRV_ATTR_ENCODING, PDO::SQLSRV_ENCODING_SYSTEM);
$proc = 'pdo_json_inout_system_encoding';
dropProc($conn, $proc);
try {
    // Verify the input decoded to U+4E2D, then return U+6587.
    $conn->exec("CREATE PROCEDURE $proc @j json OUTPUT AS BEGIN SET NOCOUNT ON;
        IF JSON_VALUE(@j, '$.s') = NCHAR(20013)
            SET @j = JSON_MODIFY(@j, '$.s', NCHAR(25991));
        ELSE SET @j = NULL;
        END");
    $stmt = $conn->prepare("{CALL $proc (?)}");
    $stmt->setAttribute(PDO::SQLSRV_ATTR_ENCODING, PDO::SQLSRV_ENCODING_DEFAULT);
    $json = array(PDO::SQLSRV_PARAM_DECLARED_STR_TYPE => PDO::SQLSRV_PARAM_DECLARED_STR_TYPE_JSON,
        PDO::SQLSRV_PARAM_DECLARED_STR_LENGTH => PDO::SQLSRV_PARAM_DECLARED_STR_LENGTH_MAX);
    $value = "{\"s\":\"\xD6\xD0\"}";
    $stmt->bindParam(1, $value, PDO::PARAM_STR | PDO::PARAM_INPUT_OUTPUT, 16, $json);
    $stmt->execute();
    while ($stmt->nextRowset()) {
    }
    var_dump($value === "{\"s\":\"\xCE\xC4\"}");
} finally {
    unset($stmt);
    dropProc($conn, $proc);
}
?>
--EXPECT--
bool(true)
