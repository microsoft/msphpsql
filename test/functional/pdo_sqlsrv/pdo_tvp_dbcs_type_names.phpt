--TEST--
PDO TVP metadata lookup keeps double-byte characters whole in type and schema names
--DESCRIPTION--
Double-byte characters whose trailing bytes equal the pattern escape character and '_': CP932
0x83 0x5C and 0x83 0x5F on a Windows CP932 ANSI code page, otherwise GBK 0x81 0x5C and 0x81 0x5F.
--ENV--
LC_ALL=zh_CN.GBK
--SKIPIF--
<?php
require(PHP_OS_FAMILY === 'Windows' ? 'skipif.inc' : 'skipif_unix_ansitests.inc');
if (PHP_OS_FAMILY === 'Windows' ? !in_array(sapi_windows_cp_get('ansi'), array(932, 936), true)
    : (PHP_OS_FAMILY !== 'Linux' || setlocale(LC_CTYPE, 'zh_CN.GBK') === false)) {
    die('skip requires a CP932 or GBK Windows ANSI code page, or Linux with an installed zh_CN.GBK locale');
}
require('skipif_azure.inc');
?>
--FILE--
<?php
require_once('MsCommon.inc');
require_once('pdo_tvp_type_names.inc');

$conn = connect(array(PDO::SQLSRV_ATTR_ENCODING => PDO::SQLSRV_ENCODING_SYSTEM));
runTvpTypeNameCases($conn, (PHP_OS_FAMILY === 'Windows' && sapi_windows_cp_get('ansi') === 932 ? "\x83\x5C\x83\x5F" : "\x81\x5C\x81\x5F") . getmypid(), 'pdoTvpNames' . getmypid());
?>
--EXPECT--
type: ["1","one"]
type and schema: ["1","two"]
empty type: ["0",null]
empty type and schema: ["0",null]
