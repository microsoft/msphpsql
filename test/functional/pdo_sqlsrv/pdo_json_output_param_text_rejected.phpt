--TEST--
A json OUTPUT procedure parameter bound as an NVARCHAR string fails with server error 257 and the statement and connection recover
--DESCRIPTION--
SQL Server refuses to implicitly convert json to nvarchar for an output parameter. This pins the current behavior:
the call fails before the procedure body runs, the bound variables keep their bind-time contents, and both the
failed statement and the connection stay usable, including for ordinary non-JSON output parameters.
--SKIPIF--
<?php
$jsonRequirement = 'server';
require('skipif_json.inc');
?>
--FILE--
<?php
require_once('MsCommon.inc');

function report257($label, PDOException $e)
{
    $matched = $e->errorInfo[0] === '42000' && $e->errorInfo[1] === 257
        && strpos($e->getMessage(), 'Implicit conversion from data type json to nvarchar') !== false;
    echo "$label: " . ($matched ? "error 257" : $e->getMessage()) . "\n";
}

function expect257($label, PDOStatement $stmt)
{
    try {
        $stmt->execute();
        echo "$label: unexpectedly succeeded\n";
    } catch (PDOException $e) {
        report257($label, $e);
    }
}

// UTF-16LE form of an ASCII string, which is what a UTF-8 INOUT string holds once bound.
function utf16le($ascii)
{
    return implode("\0", str_split($ascii)) . "\0";
}

$conn = connect();
$proc = 'pdo_json_out_text_rejected';
$textProc = 'pdo_json_out_text_rejected_nvarchar';
$table = 'pdo_json_out_text_rejected_calls';
$cleanup = function () use ($conn, $proc, $textProc, $table) {
    $conn->exec("IF OBJECT_ID('$proc', 'P') IS NOT NULL DROP PROCEDURE [$proc]");
    $conn->exec("IF OBJECT_ID('$textProc', 'P') IS NOT NULL DROP PROCEDURE [$textProc]");
    $conn->exec("IF OBJECT_ID('$table', 'U') IS NOT NULL DROP TABLE [$table]");
};
$cleanup();
$conn->exec("CREATE TABLE $table (mode int)");
$conn->exec("CREATE PROCEDURE $proc @mode int, @j json OUTPUT AS BEGIN SET NOCOUNT ON;
    INSERT INTO $table VALUES (@mode);
    IF @mode = 1 BEGIN SELECT 1 AS marker; SET @j = N'{\"a\":1}'; END
    ELSE IF @mode = 2 SET @j = N'{\"b\":2}';
    ELSE IF @mode = 3 SELECT CONVERT(nvarchar(64), @j) AS echoed;
END");
$conn->exec("CREATE PROCEDURE $textProc @t nvarchar(64) OUTPUT AS BEGIN SET NOCOUNT ON; SET @t = N'ok'; END");

try {
    $stmt = $conn->prepare("{CALL $proc (?, ?)}");

    // A failed execute keeps the raw bound buffer, so an output string keeps its original bytes followed by
    // NUL padding up to the bound capacity. The same statement fails the same way on every execute.
    $mode = 1;
    $out = 'old';
    $stmt->bindParam(1, $mode, PDO::PARAM_INT);
    $stmt->bindParam(2, $out, PDO::PARAM_STR, 64);
    expect257('OUT execute 1', $stmt);
    expect257('OUT execute 2', $stmt);
    var_dump(rtrim($out, "\0"));

    $out = null;
    expect257('OUT from NULL', $stmt);
    var_dump(rtrim($out, "\0"));

    // A UTF-8 INOUT string is converted to UTF-16 in place at bind time and keeps that form after the failure.
    $mode = 2;
    $inout = '{"x":1}';
    $stmt->bindParam(2, $inout, PDO::PARAM_STR | PDO::PARAM_INPUT_OUTPUT, 64);
    expect257('INOUT', $stmt);
    var_dump(rtrim($inout, "\0") === rtrim(utf16le('{"x":1}'), "\0"));

    $inout = null;
    expect257('INOUT from NULL', $stmt);
    var_dump(rtrim($inout, "\0"));

    echo "procedure body runs after failures: " . $conn->query("SELECT COUNT(*) FROM $table")->fetchColumn() . "\n";

    // The same statement runs once the json parameter is rebound as an input-only value.
    $mode = 3;
    $input = '{"y":2}';
    $stmt->bindParam(2, $input, PDO::PARAM_STR);
    $stmt->execute();
    var_dump($stmt->fetchColumn());
    $stmt->closeCursor();
    unset($stmt);
    echo "procedure body runs after input-only call: " . $conn->query("SELECT COUNT(*) FROM $table")->fetchColumn() . "\n";

    // Ordinary nvarchar output parameters are unaffected.
    $text = 'old';
    $stmt = $conn->prepare("{CALL $textProc (?)}");
    $stmt->bindParam(1, $text, PDO::PARAM_STR, 64);
    $stmt->execute();
    unset($stmt);
    var_dump($text);
} finally {
    unset($stmt);
    $cleanup();
}
echo "Done\n";
?>
--EXPECT--
OUT execute 1: error 257
OUT execute 2: error 257
string(3) "old"
OUT from NULL: error 257
string(0) ""
INOUT: error 257
bool(true)
INOUT from NULL: error 257
string(0) ""
procedure body runs after failures: 0
string(7) "{"y":2}"
procedure body runs after input-only call: 1
string(2) "ok"
Done
