--TEST--
Automatic PDO TVP sending preserves multiple TVPs interleaved with an ordinary stream
--SKIPIF--
<?php require('skipif.inc'); ?>
--FILE--
<?php
require_once('MsSetup.inc');
require_once('MsCommon_mid-refactor.inc');

$conn = new PDO("sqlsrv:Server=$server;Database=$databaseName;Encrypt=$encrypt", $uid, $pwd);
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$type = 'pdo_1704_stream_ids';
$proc = 'pdo_1704_stream_count';
$conn->exec("DROP PROCEDURE IF EXISTS $proc");
$conn->exec(dropTableTypeSQL($conn, $type));
$conn->exec("CREATE TYPE $type AS TABLE(id int)");
$conn->exec("CREATE PROCEDURE $proc @A $type READONLY, @B varbinary(max), @C $type READONLY AS
    SET NOCOUNT ON; SELECT (SELECT COUNT(*) FROM @A), @B, (SELECT COUNT(*) FROM @C)");
$first = [$type => [[1], [2]]];
$second = [$type => [[3]]];
$stmt = $conn->prepare("{CALL $proc(?,?,?)}");
$stmt->bindParam(1, $first, PDO::PARAM_LOB);
$stmt->bindParam(2, $stream, PDO::PARAM_LOB, 0, PDO::SQLSRV_ENCODING_BINARY);
$stmt->bindParam(3, $second, PDO::PARAM_LOB);
foreach (['', str_repeat("binary\0\xff", 4000)] as $payload) {
    $stream = fopen('php://temp', 'w+b');
    fwrite($stream, $payload);
    rewind($stream);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_NUM);
    if ($row !== ['2', $payload, '1']) {
        throw new RuntimeException('Unexpected TVP/stream result');
    }
    $stmt->closeCursor();
    fclose($stream);
}
unset($stmt);
$conn->exec("DROP PROCEDURE $proc");
$conn->exec(dropTableTypeSQL($conn, $type));
echo "PDO TVP and ordinary streams passed\n";
?>
--EXPECT--
PDO TVP and ordinary streams passed
