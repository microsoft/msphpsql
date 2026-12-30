--TEST--
PDO TVP metadata lookup finds UTF-8 type and schema names outside the database code page
--DESCRIPTION--
UTF-8 type and schema names outside the database code page, sent to ODBC as UTF-16.
--SKIPIF--
<?php require('skipif.inc'); ?>
--FILE--
<?php
require_once('MsCommon.inc');
require_once('pdo_tvp_type_names.inc');

$conn = connect(array(PDO::SQLSRV_ATTR_ENCODING => PDO::SQLSRV_ENCODING_UTF8));
runTvpTypeNameCases($conn, "表ソ" . getmypid(), 'pdoTvpNames' . getmypid());
?>
--EXPECT--
type: ["1","one"]
type and schema: ["1","two"]
empty type: ["0",null]
empty type and schema: ["0",null]
