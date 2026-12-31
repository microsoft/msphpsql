--TEST--
SQLSRV native json OUT and INOUT stored procedure parameters with a capacity in UTF-16 code units
--DESCRIPTION--
SQLSRV_SQLTYPE_JSON(n) binds a json OUTPUT parameter with a capacity of n UTF-16 code units. Covers NULL, Unicode
with a surrogate pair, exact fit, overflow under both WarningsReturnAsErrors settings without publishing any output,
INOUT input longer than the capacity rejected before execution, statement reuse after an overflow, a non-JSON
sibling output, and rejected bindings. An overflow is reported after the procedure ran, so its autocommitted changes
persist.
--SKIPIF--
<?php $jsonRequirement = 'native'; require('skipif_json.inc'); ?>
--FILE--
<?php
require_once('MsCommon.inc');

$conn = connect(array('CharacterSet' => 'UTF-8'));
$proc = 'srv_json_output_param';
$log = 'srv_json_output_param_log';
dropProc($conn, $proc);
dropTable($conn, $log);
sqlsrv_query($conn, "CREATE TABLE $log (mode int)");
// The Unicode value {"u":"é😀"} is 11 UTF-16 code units and 13 UTF-8 bytes.
$sql = "CREATE PROCEDURE $proc @mode int, @j json OUTPUT, @k nvarchar(16) OUTPUT AS BEGIN SET NOCOUNT ON;
    INSERT INTO $log VALUES (@mode); SET @k = N'sib';
    IF @mode = 0 SET @j = NULL;
    ELSE IF @mode = 1 SET @j = N'{\"u\":\"' + NCHAR(233) + NCHAR(55357) + NCHAR(56832) + N'\"}';
    ELSE IF @mode = 2 SET @j = JSON_MODIFY(@j, '$.e', 1);
    ELSE IF @mode = 3 SET @j = CONCAT(N'[\"', REPLICATE(N'x', 100), N'\"]');
    END";
if (!sqlsrv_query($conn, $sql)) {
    die(print_r(sqlsrv_errors(), true));
}

function runJsonProc($conn, $label, $mode, $dir, $sqlType, $j, $phpType = null)
{
    global $proc;
    $k = 'old';
    $phpType = $phpType ?? SQLSRV_PHPTYPE_STRING('UTF-8');
    $stmt = sqlsrv_query($conn, "{CALL $proc (?, ?, ?)}", array($mode,
        array(&$j, $dir, $phpType, $sqlType),
        array(&$k, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR(16))));
    if ($stmt !== false) {
        do {
            $next = sqlsrv_next_result($stmt);
        } while ($next === true);
        sqlsrv_free_stmt($stmt);
        if ($next === false) {
            $stmt = false;
        }
    }
    if ($stmt === false) {
        $e = sqlsrv_errors();
        echo "$label: ", $e[0]['SQLSTATE'], ' ', $e[0]['code'], ' j=', var_export($j, true),
            ' k=', var_export(is_string($k) ? rtrim($k, "\0") : $k, true), "\n";
    } else {
        echo "$label: ok j=", var_export($j, true), ' k=', var_export($k, true), "\n";
    }
}

$unicode = "{\"u\":\"\u{e9}\u{1F600}\"}";
try {
    runJsonProc($conn, 'OUT null', 0, SQLSRV_PARAM_OUT, SQLSRV_SQLTYPE_JSON(10), 'old');
    runJsonProc($conn, 'OUT unicode exact fit', 1, SQLSRV_PARAM_OUT, SQLSRV_SQLTYPE_JSON(11), 'old');
    runJsonProc($conn, 'OUT 4000', 1, SQLSRV_PARAM_OUT, SQLSRV_SQLTYPE_JSON(4000), null);
    runJsonProc($conn, 'OUT one unit short', 1, SQLSRV_PARAM_OUT, SQLSRV_SQLTYPE_JSON(10), 'old');
    sqlsrv_configure('WarningsReturnAsErrors', 0);
    runJsonProc($conn, 'OUT one unit short, warnings off', 1, SQLSRV_PARAM_OUT, SQLSRV_SQLTYPE_JSON(10), 'old');
    sqlsrv_configure('WarningsReturnAsErrors', 1);
    runJsonProc($conn, 'INOUT modify', 2, SQLSRV_PARAM_INOUT, SQLSRV_SQLTYPE_JSON(64), '{"x":1}');
    runJsonProc($conn, 'INOUT null', 2, SQLSRV_PARAM_INOUT, SQLSRV_SQLTYPE_JSON(64), null);
    runJsonProc($conn, 'INOUT input exact fit', 0, SQLSRV_PARAM_INOUT, SQLSRV_SQLTYPE_JSON(11), $unicode);
    runJsonProc($conn, 'INOUT input too long', 2, SQLSRV_PARAM_INOUT, SQLSRV_SQLTYPE_JSON(10), $unicode);
    runJsonProc($conn, 'INOUT input over 4 bytes per unit', 2, SQLSRV_PARAM_INOUT, SQLSRV_SQLTYPE_JSON(10), str_repeat(' ', 42) . '{}');
    runJsonProc($conn, 'INOUT int value', 2, SQLSRV_PARAM_INOUT, SQLSRV_SQLTYPE_JSON(64), 5);
    runJsonProc($conn, 'OUT without size', 1, SQLSRV_PARAM_OUT, SQLSRV_SQLTYPE_JSON, 'old');
    runJsonProc($conn, 'OUT max size', 1, SQLSRV_PARAM_OUT, SQLSRV_SQLTYPE_JSON('max'), 'old');
    runJsonProc($conn, 'INOUT without size', 2, SQLSRV_PARAM_INOUT, SQLSRV_SQLTYPE_JSON, '{}');
    runJsonProc($conn, 'OUT int PHP type', 1, SQLSRV_PARAM_OUT, SQLSRV_SQLTYPE_JSON(10), 'old', SQLSRV_PHPTYPE_INT);

    // A prepared statement stays usable after an overflow.
    $mode = 1;
    $j = 'old';
    $k = 'old';
    $stmt = sqlsrv_prepare($conn, "{CALL $proc (?, ?, ?)}", array(&$mode,
        array(&$j, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_JSON(11)),
        array(&$k, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR(16))));
    foreach (array(1, 3, 0, 1) as $mode) {
        $j = 'old';
        $k = 'old';
        if (sqlsrv_execute($stmt)) {
            echo "prepared mode $mode: ok ", var_export($j === $unicode ? 'unicode' : $j, true), " $k\n";
        } else {
            $e = sqlsrv_errors();
            echo "prepared mode $mode: ", $e[0]['SQLSTATE'], ' ', $e[0]['code'], ' ', var_export($j, true), "\n";
        }
    }
    sqlsrv_free_stmt($stmt);

    // Overflows happen after the procedure ran; rejected bindings never run it.
    $stmt = sqlsrv_query($conn, "SELECT mode, COUNT(*) FROM $log GROUP BY mode ORDER BY mode");
    while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_NUMERIC)) {
        echo "log mode $row[0]: $row[1]\n";
    }
    sqlsrv_free_stmt($stmt);
} finally {
    dropProc($conn, $proc);
    dropTable($conn, $log);
    sqlsrv_close($conn);
}
echo "Done\n";
?>
--EXPECT--
OUT null: ok j=NULL k='sib'
OUT unicode exact fit: ok j='{"u":"é😀"}' k='sib'
OUT 4000: ok j='{"u":"é😀"}' k='sib'
OUT one unit short: 01004 0 j='old' k='old'
OUT one unit short, warnings off: IMSSP -58 j='old' k='old'
INOUT modify: ok j='{"x":1,"e":1}' k='sib'
INOUT null: ok j=NULL k='sib'
INOUT input exact fit: ok j=NULL k='sib'
INOUT input too long: IMSSP -139 j='{"u":"é😀"}' k='old'
INOUT input over 4 bytes per unit: IMSSP -139 j='                                          {}' k='old'
INOUT int value: IMSSP -34 j=5 k='old'
OUT without size: IMSSP -31 j='old' k='old'
OUT max size: IMSSP -31 j='old' k='old'
INOUT without size: IMSSP -31 j='{}' k='old'
OUT int PHP type: IMSSP -138 j='old' k='old'
prepared mode 1: ok 'unicode' sib
prepared mode 3: 01004 0 'old'
prepared mode 0: ok NULL sib
prepared mode 1: ok 'unicode' sib
log mode 0: 3
log mode 1: 6
log mode 2: 2
log mode 3: 1
Done
