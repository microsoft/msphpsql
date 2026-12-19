--TEST--
Native parameter copies preserve output values and prepared-statement reuse
--SKIPIF--
<?php require('skipif.inc'); ?>
--FILE--
<?php
require_once('MsCommon.inc');

$releasedOutputs = 0;
class PendingOutput {
    public function __destruct() {
        $GLOBALS['releasedOutputs']++;
    }
}

$conn = connect();
$proc = 'srv_1704_binding_ownership';
dropProc($conn, $proc);
$sql = "CREATE PROCEDURE $proc @s nvarchar(16) OUTPUT, @i int OUTPUT,
    @f float OUTPUT, @b varbinary(3) OUTPUT, @n nvarchar(4) OUTPUT, @e nvarchar(4) OUTPUT
    AS BEGIN SET NOCOUNT ON; SELECT 1 AS marker;
    SET @s = REPLICATE(NCHAR(8364), 16); SET @i = @i + 1; SET @f = @f + 0.5;
    SET @b = 0x0001FF; SET @n = NULL; SET @e = N''; END";
if (!sqlsrv_query($conn, $sql)) {
    die(print_r(sqlsrv_errors(), true));
}
try {
    $text = str_repeat("\xE2\x82\xAC", 21);
    $integer = 10;
    $float = 1.25;
    $binary = $null = $empty = 'old';
    $params = [
        [&$text, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR(16)],
        [&$integer, SQLSRV_PARAM_INOUT, SQLSRV_PHPTYPE_INT, SQLSRV_SQLTYPE_INT],
        [&$float, SQLSRV_PARAM_INOUT, SQLSRV_PHPTYPE_FLOAT, SQLSRV_SQLTYPE_FLOAT],
        [&$binary, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_STRING(SQLSRV_ENC_BINARY), SQLSRV_SQLTYPE_VARBINARY(3)],
        [&$null, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR(4)],
        [&$empty, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR(4)],
    ];
    $stmt = sqlsrv_prepare($conn, "{CALL $proc(?, ?, ?, ?, ?, ?)}", $params);
    if (!$stmt) {
        die(print_r(sqlsrv_errors(), true));
    }
    for ($pass = 1; $pass <= 3; $pass++) {
        if (!sqlsrv_execute($stmt)) {
            die(print_r(sqlsrv_errors(), true));
        }
        $text = 17;
        $integer = ['changed while output is pending'];
        $float = null;
        $binary = new PendingOutput();
        $null = 3.5;
        $empty = true;
        while (($next = sqlsrv_next_result($stmt)) === true) {}
        if ($next === false) {
            die(print_r(sqlsrv_errors(), true));
        }
        if ($releasedOutputs !== $pass) {
            throw new RuntimeException('Replaced output value was not released');
        }
        var_dump($text === str_repeat("\xE2\x82\xAC", 16),
            $integer === 10 + $pass, $float === 1.25 + 0.5 * $pass,
            $binary === "\x00\x01\xFF", $null === null, $empty === '');
        $text = str_repeat("\xE2\x82\xAC", 21);
        $binary = $null = $empty = 'old';
    }
    sqlsrv_free_stmt($stmt);
} finally {
    dropProc($conn, $proc);
    sqlsrv_close($conn);
}
?>
--EXPECT--
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
