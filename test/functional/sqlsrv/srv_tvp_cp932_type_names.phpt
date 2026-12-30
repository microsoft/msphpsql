--TEST--
TVP metadata lookup finds type and schema names in a CP932 locale
--DESCRIPTION--
Type and schema names in the CP932 locale, which msodbcsql on Linux does not support for narrow strings
(it assumes UTF-8): the driver converts them from CP932 itself. 0x83 0x5C and 0x95 0x5C have trailing
bytes equal to the pattern escape character. UTF-8 "\xE3\x81\x82" (U+3042) contains 0x82 0x5F before '_',
which must still be escaped although 0x82 is a CP932 lead byte.
--ENV--
PHPT_EXEC=true
LC_ALL=ja_JP.CP932
--SKIPIF--
<?php
require('skipif_unix_ansitests.inc');
if (PHP_OS_FAMILY !== 'Linux' || setlocale(LC_CTYPE, 'ja_JP.CP932') === false) {
    die('skip requires Linux with an installed ja_JP.CP932 locale');
}
require('skipif_azure.inc');
?>
--FILE--
<?php
require_once('MsCommon.inc');
require_once('srv_tvp_type_names.inc');

$conn = connect(array('CharacterSet' => SQLSRV_ENC_CHAR));
runTvpTypeNameCases($conn, "\x83\x5C\x95\x5C" . getmypid(), 'srvTvpNames' . getmypid());
runTvpTypeNameCases(connect(array('CharacterSet' => 'UTF-8')), "\xE3\x81\x82", 'srvTvpNamesU' . getmypid());
?>
--EXPECT--
type: [1,"one"]
type and schema: [1,"two"]
empty type: [0,null]
empty type and schema: [0,null]
type: [1,"one"]
type and schema: [1,"two"]
empty type: [0,null]
empty type and schema: [0,null]
