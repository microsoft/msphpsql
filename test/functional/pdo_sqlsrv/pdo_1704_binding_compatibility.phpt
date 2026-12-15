--TEST--
Owned ODBC bindings preserve PDO named inputs, streams and output parameters across executions
--SKIPIF--
<?php require('skipif.inc'); ?>
--FILE--
<?php
require_once('MsSetup.inc');
require_once('MsCommon_mid-refactor.inc');
$conn = new PDO("sqlsrv:Server=$server;Database=$databaseName;Encrypt=$encrypt", $uid, $pwd);
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$proc = 'pdo_1704_binding_compatibility';
$conn->exec(dropProcSQL($conn, $proc));
$conn->exec("CREATE PROCEDURE $proc @i int, @s nvarchar(32), @b varbinary(max),
    @oi int OUTPUT, @os nvarchar(32) OUTPUT AS
    SET NOCOUNT ON; SELECT @i, @s, DATALENGTH(@b);
    SET @oi = @i + 1; SET @os = @s");
$stmt = $conn->prepare("{CALL $proc(:i,:s,:b,:oi,:os)}");
$i = 0;
$text = '';
$stream = null;
$outInt = 0;
$outText = '';
// Bind out of ordinal order to exercise the whole-pass reset boundary.
$stmt->bindParam(':os', $outText, PDO::PARAM_STR | PDO::PARAM_INPUT_OUTPUT, 32);
$stmt->bindParam(':b', $stream, PDO::PARAM_LOB, 0, PDO::SQLSRV_ENCODING_BINARY);
$stmt->bindParam(':i', $i, PDO::PARAM_INT);
$stmt->bindParam(':oi', $outInt, PDO::PARAM_INT | PDO::PARAM_INPUT_OUTPUT, 4);
$stmt->bindParam(':s', $text, PDO::PARAM_STR);
foreach (['', "text\xc3\xa9", 'last'] as $i => $text) {
    $payload = str_repeat("binary\0\xff", $i * 2000);
    $stream = fopen('php://temp', 'w+b');
    fwrite($stream, $payload);
    rewind($stream);
    $stmt->execute();
    if ($stmt->fetch(PDO::FETCH_NUM) !== [(string)$i, $text, (string)strlen($payload)]) {
        throw new RuntimeException('Input binding changed');
    }
    $stmt->closeCursor();
    if ($outInt !== $i + 1 || $outText !== $text) {
        throw new RuntimeException('Output binding changed');
    }
    fclose($stream);
}
unset($stmt);
$conn->exec("DROP PROCEDURE $proc");
echo "PDO binding compatibility preserved\n";
?>
--EXPECT--
PDO binding compatibility preserved
