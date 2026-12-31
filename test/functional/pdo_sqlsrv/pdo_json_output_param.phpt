--TEST--
PDO_SQLSRV native json OUT and INOUT stored procedure parameters with a capacity in UTF-16 code units
--DESCRIPTION--
With the PDO::SQLSRV_PARAM_DECLARED_STR_TYPE_JSON declaration, the bindParam maxLength of an output parameter is its
capacity in UTF-16 code units, excluding the terminator. Covers NULL, Unicode with a surrogate pair, exact fit,
overflow without publishing any output, INOUT input longer than the capacity rejected before execution, reuse of the
statement after errors, a non-JSON sibling output, and rejected bindings. An overflow is reported after the procedure
ran, so its autocommitted changes persist.
--SKIPIF--
<?php $jsonRequirement = 'native'; require('skipif_json.inc'); ?>
--FILE--
<?php
require_once('MsCommon_mid-refactor.inc');

$conn = connect('', array(), PDO::ERRMODE_EXCEPTION, true);
$proc = 'pdo_json_output_param';
$log = 'pdo_json_output_param_log';
dropProc($conn, $proc);
dropTable($conn, $log);
$conn->exec("CREATE TABLE $log (mode int)");
// The Unicode value {"u":"é😀"} is 11 UTF-16 code units and 13 UTF-8 bytes.
$conn->exec("CREATE PROCEDURE $proc @mode int, @j json OUTPUT, @k nvarchar(16) OUTPUT AS BEGIN SET NOCOUNT ON;
    INSERT INTO $log VALUES (@mode); SET @k = N'sib';
    IF @mode = 0 SET @j = NULL;
    ELSE IF @mode = 1 SET @j = N'{\"u\":\"' + NCHAR(233) + NCHAR(55357) + NCHAR(56832) + N'\"}';
    ELSE IF @mode = 2 SET @j = JSON_MODIFY(@j, '$.e', 1);
    ELSE IF @mode = 3 SET @j = CONCAT(N'[\"', REPLICATE(N'x', 3996), N'\"]');
    ELSE IF @mode = 4 SET @j = CONCAT(N'[\"', REPLICATE(CONVERT(nvarchar(max), N'x'), 99996), N'\"]');
    END");

$json = array(PDO::SQLSRV_PARAM_DECLARED_STR_TYPE => PDO::SQLSRV_PARAM_DECLARED_STR_TYPE_JSON,
    PDO::SQLSRV_PARAM_DECLARED_STR_LENGTH => PDO::SQLSRV_PARAM_DECLARED_STR_LENGTH_MAX);
$stmt = $conn->prepare("{CALL $proc (?, ?, ?)}");
$stmt->setAttribute(PDO::SQLSRV_ATTR_PARAM_METADATA, array(2 => $json));

function runJsonProc($stmt, $label, $mode, $inout, $maxLength, $j, $type = PDO::PARAM_STR, $metadata = null)
{
    $k = 'old';
    try {
        $stmt->bindValue(1, $mode, PDO::PARAM_INT);
        $type |= $inout ? PDO::PARAM_INPUT_OUTPUT : 0;
        if ($metadata === null) {
            $stmt->bindParam(2, $j, $type, $maxLength);
        } else {
            $stmt->bindParam(2, $j, $type, $maxLength, $metadata);
        }
        $stmt->bindParam(3, $k, PDO::PARAM_STR, 16);
        $stmt->execute();
        while ($stmt->nextRowset()) {
        }
        $stmt->closeCursor();
        $result = 'ok';
    } catch (PDOException $e) {
        $result = $e->errorInfo[0] . ' ' . $e->errorInfo[1];
        $stmt->closeCursor();
    }
    $shown = is_string($j) && strlen($j) > 40 ? 'length ' . strlen($j) : var_export($j, true);
    echo "$label: $result j=$shown k=", var_export(is_string($k) ? rtrim($k, "\0") : $k, true), "\n";
}

$unicode = "{\"u\":\"\u{e9}\u{1F600}\"}";
try {
    runJsonProc($stmt, 'OUT null', 0, false, 10, 'old');
    runJsonProc($stmt, 'OUT unicode exact fit', 1, false, 11, 'old');
    runJsonProc($stmt, 'OUT one unit short', 1, false, 10, 'old');
    runJsonProc($stmt, 'OUT 4000 exact fit', 3, false, 4000, null);
    runJsonProc($stmt, 'OUT 4000 one unit short', 3, false, 3999, null);
    runJsonProc($stmt, 'INOUT modify', 2, true, 64, '{"x":1}');
    runJsonProc($stmt, 'INOUT null', 2, true, 64, null);
    runJsonProc($stmt, 'INOUT input exact fit', 0, true, 11, $unicode);
    runJsonProc($stmt, 'INOUT input too long', 2, true, 10, $unicode);
    runJsonProc($stmt, 'INOUT without maxLength', 2, true, 0, '{}');
    if (PHP_INT_SIZE === 8) {
        runJsonProc($stmt, 'OUT 100000 exact fit', 4, false, 100000, null);
        runJsonProc($stmt, 'OUT 100000 one unit short', 4, false, 99999, null);
    } else {
        echo "OUT 100000 exact fit: 64-bit only\nOUT 100000 one unit short: 64-bit only\n";
    }
    runJsonProc($stmt, 'OUT maxLength too large', 1, false, PHP_INT_SIZE === 8 ? 1073741823 : 4001, 'old');
    runJsonProc($stmt, 'OUT non-string type', 1, false, 11, 0, PDO::PARAM_INT);
    $stmt->setAttribute(PDO::SQLSRV_ATTR_PARAM_METADATA, array());
    runJsonProc($stmt, 'OUT after errors with binding metadata', 1, false, 11, 'old', PDO::PARAM_STR, $json);

    // Overflows happen after the procedure ran; rejected bindings never run it.
    unset($stmt);
    foreach ($conn->query("SELECT mode, COUNT(*) FROM $log GROUP BY mode ORDER BY mode", PDO::FETCH_NUM) as $row) {
        echo "log mode $row[0]: $row[1]\n";
    }
} finally {
    unset($stmt);
    dropProc($conn, $proc);
    dropTable($conn, $log);
}
echo "Done\n";
?>
--EXPECTF--
OUT null: ok j=NULL k='sib'
OUT unicode exact fit: ok j='{"u":"é😀"}' k='sib'
OUT one unit short: IMSSP -54 j='old' k='old'
OUT 4000 exact fit: ok j=length 4000 k='sib'
OUT 4000 one unit short: IMSSP -54 j=NULL k='old'
INOUT modify: ok j='{"x":1,"e":1}' k='sib'
INOUT null: ok j=NULL k='sib'
INOUT input exact fit: ok j=NULL k='sib'
INOUT input too long: IMSSP -118 j='{"u":"é😀"}' k='old'
INOUT without maxLength: IMSSP -56 j='{}' k='old'
OUT 100000 exact fit: %r(ok j=length 100000 k='sib'|64-bit only)%r
OUT 100000 one unit short: %r(IMSSP -54 j=NULL k='old'|64-bit only)%r
OUT maxLength too large: IMSSP -117 j='old' k='old'
OUT non-string type: IMSSP -117 j=0 k='old'
OUT after errors with binding metadata: ok j='{"u":"é😀"}' k='sib'
log mode 0: 2
log mode 1: 3
log mode 2: 2
log mode 3: 2%r(\nlog mode 4: 2)?%r
Done
