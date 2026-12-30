--TEST--
A json OUTPUT procedure parameter bound as NVARCHAR fails with server error 257 and the statement and connection recover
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

function report257($label)
{
    $errors = sqlsrv_errors();
    $matched = is_array($errors) && $errors[0]['SQLSTATE'] === '42000' && $errors[0]['code'] === 257
        && strpos($errors[0]['message'], 'Implicit conversion from data type json to nvarchar') !== false;
    echo "$label: " . ($matched ? "error 257" : print_r($errors, true)) . "\n";
}

// UTF-16LE form of an ASCII string, which is what a UTF-8 INOUT string holds once bound.
function utf16le($ascii)
{
    return implode("\0", str_split($ascii)) . "\0";
}

function countCalls($conn, $table)
{
    $stmt = sqlsrv_query($conn, "SELECT COUNT(*) FROM $table");
    sqlsrv_fetch($stmt);
    return (int) sqlsrv_get_field($stmt, 0);
}

$conn = connect();
$proc = 'srv_json_out_text_rejected';
$textProc = 'srv_json_out_text_rejected_nvarchar';
$table = 'srv_json_out_text_rejected_calls';
dropProc($conn, $proc);
dropProc($conn, $textProc);
dropTable($conn, $table);

$setup = array(
    "CREATE TABLE $table (mode int)",
    "CREATE PROCEDURE $proc @mode int, @j json OUTPUT AS BEGIN SET NOCOUNT ON;
        INSERT INTO $table VALUES (@mode);
        IF @mode = 1 BEGIN SELECT 1 AS marker; SET @j = N'{\"a\":1}'; END
        ELSE IF @mode = 2 SET @j = N'{\"b\":2}';
        ELSE IF @mode = 3 SELECT CONVERT(nvarchar(64), @j) AS echoed;
    END",
    "CREATE PROCEDURE $textProc @t nvarchar(64) OUTPUT AS BEGIN SET NOCOUNT ON; SET @t = N'ok'; END",
);
foreach ($setup as $sql) {
    if (!sqlsrv_query($conn, $sql)) {
        die(print_r(sqlsrv_errors(), true));
    }
}

$call = "{CALL $proc (?, ?)}";
try {
    // A failed execute keeps the raw bound buffer (see sqlsrv_1704_output_partial_after_rowset), so an OUT
    // string keeps its original bytes followed by NUL padding up to the bound capacity.
    $out = 'old';
    $stmt = sqlsrv_query($conn, $call, array(1,
        array(&$out, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR(64))));
    var_dump($stmt);
    report257('OUT nvarchar(64)');
    var_dump(rtrim($out, "\0"));

    $out = null;
    $stmt = sqlsrv_query($conn, $call, array(1,
        array(&$out, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR('max'))));
    var_dump($stmt);
    report257('OUT nvarchar(max) from NULL');
    var_dump(rtrim($out, "\0"));

    // A UTF-8 INOUT string is converted to UTF-16 in place at bind time and keeps that form after the failure.
    $inout = '{"x":1}';
    $stmt = sqlsrv_query($conn, $call, array(2,
        array(&$inout, SQLSRV_PARAM_INOUT, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR(64))));
    var_dump($stmt);
    report257('INOUT nvarchar(64)');
    var_dump(rtrim($inout, "\0") === rtrim(utf16le('{"x":1}'), "\0"));

    $inout = null;
    $stmt = sqlsrv_query($conn, $call, array(2,
        array(&$inout, SQLSRV_PARAM_INOUT, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR(64))));
    var_dump($stmt);
    report257('INOUT nvarchar(64) from NULL');
    var_dump(rtrim($inout, "\0"));

    // The same prepared statement fails the same way on every execute and can still be freed.
    $out = 'old';
    $prepared = sqlsrv_prepare($conn, $call, array(1,
        array(&$out, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR(64))));
    var_dump($prepared !== false);
    for ($pass = 1; $pass <= 2; $pass++) {
        var_dump(sqlsrv_execute($prepared));
        report257("prepared execute $pass");
    }
    var_dump(rtrim($out, "\0"));
    var_dump(sqlsrv_free_stmt($prepared));

    echo "procedure body runs after failures: " . countCalls($conn, $table) . "\n";

    // The connection still runs the procedure when the json parameter is passed as an input-only value.
    $stmt = sqlsrv_query($conn, $call, array(3, '{"y":2}'));
    var_dump($stmt !== false && sqlsrv_fetch($stmt));
    var_dump(sqlsrv_get_field($stmt, 0));
    sqlsrv_free_stmt($stmt);
    echo "procedure body runs after input-only call: " . countCalls($conn, $table) . "\n";

    // Ordinary nvarchar output parameters are unaffected.
    $text = 'old';
    $stmt = sqlsrv_query($conn, "{CALL $textProc (?)}", array(
        array(&$text, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR(64))));
    var_dump($stmt !== false);
    sqlsrv_free_stmt($stmt);
    var_dump($text);
} finally {
    dropProc($conn, $proc);
    dropProc($conn, $textProc);
    dropTable($conn, $table);
    sqlsrv_close($conn);
}
echo "Done\n";
?>
--EXPECT--
bool(false)
OUT nvarchar(64): error 257
string(3) "old"
bool(false)
OUT nvarchar(max) from NULL: error 257
string(0) ""
bool(false)
INOUT nvarchar(64): error 257
bool(true)
bool(false)
INOUT nvarchar(64) from NULL: error 257
string(0) ""
bool(true)
bool(false)
prepared execute 1: error 257
bool(false)
prepared execute 2: error 257
string(3) "old"
bool(true)
procedure body runs after failures: 0
bool(true)
string(7) "{"y":2}"
procedure body runs after input-only call: 1
bool(true)
string(2) "ok"
Done
