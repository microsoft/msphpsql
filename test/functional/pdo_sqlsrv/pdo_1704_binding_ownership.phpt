--TEST--
Native parameter copies preserve PDO output values, record replacement, and failed binding recovery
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
$proc = 'pdo_1704_binding_ownership';
dropProc($conn, $proc);
$conn->exec("CREATE PROCEDURE $proc @s nvarchar(16) OUTPUT, @i int OUTPUT,
    @b varbinary(3) OUTPUT, @n nvarchar(4) OUTPUT, @e nvarchar(4) OUTPUT
    AS BEGIN SET NOCOUNT ON; SELECT 1 AS marker;
    SET @s = REPLICATE(NCHAR(8364), 16); SET @i = @i + 1;
    SET @b = 0x0001FF; SET @n = NULL; SET @e = N''; END");
try {
    $text = str_repeat("\xE2\x82\xAC", 21);
    $integer = 10;
    $binary = $null = $empty = 'old';
    $stmt = $conn->prepare("{CALL $proc(?, ?, ?, ?, ?)}");
    $stmt->bindParam(1, $text, PDO::PARAM_STR, 16);
    $stmt->bindParam(2, $integer, PDO::PARAM_INT | PDO::PARAM_INPUT_OUTPUT, 4);
    $stmt->bindParam(3, $binary, PDO::PARAM_STR, 3, PDO::SQLSRV_ENCODING_BINARY);
    $stmt->bindParam(4, $null, PDO::PARAM_STR, 4);
    $stmt->bindParam(5, $empty, PDO::PARAM_STR, 4);
    for ($pass = 1; $pass <= 3; $pass++) {
        $stmt->execute();
        $text = 17;
        $integer = ['changed while output is pending'];
        $binary = new PendingOutput();
        $null = 3.5;
        $empty = true;
        $stmt->closeCursor();
        if ($releasedOutputs !== $pass) {
            throw new RuntimeException('Replaced output value was not released');
        }
        var_dump($text === str_repeat("\xE2\x82\xAC", 16), $integer === 10 + $pass,
            $binary === "\x00\x01\xFF", $null === null, $empty === '');
        $text = str_repeat("\xE2\x82\xAC", 21);
        $binary = $null = $empty = 'old';
    }

    $inputText = 'input-only';
    $inputInteger = 27;
    $stmt->bindParam(1, $inputText, PDO::PARAM_STR);
    $stmt->bindParam(2, $inputInteger, PDO::PARAM_INT);
    $text = 'x';
    $integer = ['unbound output'];
    $stmt->execute();
    $stmt->closeCursor();
    var_dump($text === 'x', $integer === ['unbound output'],
        $inputText === 'input-only', $inputInteger === 27,
        $binary === "\x00\x01\xFF", $null === null, $empty === '');

    $integer = 10;
    $stmt->bindParam(1, $text, PDO::PARAM_STR, 16);
    $stmt->bindParam(2, $integer, PDO::PARAM_INT | PDO::PARAM_INPUT_OUTPUT, 4);
    $stmt->execute();
    $stmt->closeCursor();
    var_dump($text === str_repeat("\xE2\x82\xAC", 16), $integer === 11);
    unset($stmt);

    $stmt = $conn->prepare('SELECT CAST(? AS int)');
    for ($pass = 1; $pass <= 3; $pass++) {
        $stmt->execute([$pass]);
        var_dump((int) $stmt->fetchColumn() === $pass);
        $stmt->closeCursor();
    }
    unset($stmt);

    $stmt = $conn->prepare('SELECT ?, ?');
    $input = str_repeat('x', 1024 * 1024);
    $output = 'output';
    $stmt->bindParam(1, $input, PDO::PARAM_STR);
    $stmt->bindParam(2, $output, PDO::PARAM_STR | PDO::PARAM_INPUT_OUTPUT, -1);
    $failures = 0;
    for ($pass = 0; $pass < 16; $pass++) {
        try {
            $stmt->execute();
        } catch (PDOException $e) {
            $failures++;
        }
    }
    unset($stmt, $input, $output);
    var_dump($failures === 16, (int) $conn->query('SELECT 1')->fetchColumn() === 1);

    // The same statement must recover after a failed execute when only the bound value is corrected.
    $stmt = $conn->prepare('SELECT CAST(? AS int), CAST(? AS int)');
    $first = 1;
    $second = 'not a number';
    $stmt->bindParam(1, $first, PDO::PARAM_STR);
    $stmt->bindParam(2, $second, PDO::PARAM_STR);
    try {
        $stmt->execute();
        var_dump(false);
    } catch (PDOException $e) {
        var_dump(strpos($e->getMessage(), 'Conversion failed') !== false);
    }
    $second = '2';
    $stmt->execute();
    var_dump($stmt->fetch(PDO::FETCH_NUM) === ['1', '2']);
    $stmt->closeCursor();
    unset($stmt);

    // A later parameter failing while binding must not poison the statement for a corrected retry.
    $stmt = $conn->prepare('SELECT ?, CAST(? AS varchar(10))');
    $earlier = 5;
    $later = new stdClass;
    $stmt->bindParam(1, $earlier, PDO::PARAM_INT);
    // An object value is rejected inside the EXEC_PRE hook after parameter 1 was bound.
    $stmt->bindParam(2, $later, PDO::PARAM_INT);
    try {
        $stmt->execute();
        var_dump(false);
    } catch (PDOException $e) {
        var_dump(strpos($e->getMessage(), 'invalid type for parameter 2') !== false);
    }
    $later = 'abc';
    $stmt->execute();
    var_dump($stmt->fetch(PDO::FETCH_NUM) === ['5', 'abc']);
    $stmt->closeCursor();
    unset($stmt);

    // Delivered outputs must not stay referenced by the statement once all results are consumed.
    $stmt = $conn->prepare('SELECT ?');
    $delivered = 'value';
    $stmt->bindParam(1, $delivered, PDO::PARAM_STR | PDO::PARAM_INPUT_OUTPUT, 16);
    $refs = function () use (&$delivered) {
        ob_start();
        debug_zval_dump([&$delivered]);
        preg_match('/reference refcount\((\d+)\)/', ob_get_clean(), $m);
        return (int)$m[1];
    };
    $bound = $refs();
    $stmt->execute();
    $retained = $refs();
    $stmt->closeCursor();
    // The original binding is still registered; the driver must have dropped its own reference.
    var_dump($retained > $bound && $refs() === $bound);
} finally {
    unset($stmt);
    dropProc($conn, $proc);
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
