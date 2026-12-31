--TEST--
TVP metadata lookup finds UTF-8 type and schema names outside the database code page
--DESCRIPTION--
UTF-8 type and schema names outside the database code page, sent to ODBC as UTF-16.
--ENV--
PHPT_EXEC=true
--SKIPIF--
<?php require('skipif_azure.inc'); ?>
--FILE--
<?php
require_once('MsCommon.inc');
require_once('srv_tvp_type_names.inc');

$conn = connect(array('CharacterSet' => 'UTF-8'));
runTvpTypeNameCases($conn, "表ソ" . getmypid(), 'srvTvpNames' . getmypid());
?>
--EXPECT--
type: [1,"one"]
type and schema: [1,"two"]
empty type: [0,null]
empty type and schema: [0,null]
