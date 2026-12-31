--TEST--
PDO TVP metadata lookup finds UTF-8 type and schema names outside the database code page
--DESCRIPTION--
UTF-8 type and schema names outside the database code page, sent to ODBC as UTF-16. A statement that ran
an empty TVP bound with the system encoding must decode a rebound UTF-8 type name as UTF-8. The GBK locale makes
the system encoding differ from UTF-8 on Linux; Windows uses its ANSI code page.
--ENV--
LC_ALL=zh_CN.GBK
--SKIPIF--
<?php require('skipif_azure.inc'); ?>
--FILE--
<?php
require_once('MsCommon.inc');
require_once('pdo_tvp_type_names.inc');

$conn = connect(array(PDO::SQLSRV_ATTR_ENCODING => PDO::SQLSRV_ENCODING_UTF8));
runTvpTypeNameCases($conn, "表ソ" . getmypid(), 'pdoTvpNames' . getmypid(), function ($conn, $p) {
    $conn->exec('CREATE TYPE dbo.AsciiT AS TABLE (id int, label nvarchar(10))');
    $stmt = $conn->prepare('SELECT COUNT(*), MAX(label) FROM ?');
    $binds = array(array(array('AsciiT' => array()), PDO::SQLSRV_ENCODING_SYSTEM), array(array("{$p}_T" => array(array(3, 'three'))), PDO::SQLSRV_ENCODING_UTF8));
    foreach ($binds as $i => $bind) {
        try {
            $stmt->bindParam(1, $bind[0], PDO::PARAM_LOB, 0, $bind[1]);
            $stmt->execute();
            echo "rebind $i: " . json_encode($stmt->fetch(PDO::FETCH_NUM)) . "\n";
            $stmt->closeCursor();
        } catch (PDOException $e) {
            echo "rebind $i: {$e->getMessage()}\n";
        }
    }
});
?>
--EXPECT--
type: ["1","one"]
type and schema: ["1","two"]
empty type: ["0",null]
empty type and schema: ["0",null]
rebind 0: ["0",null]
rebind 1: ["1","three"]
