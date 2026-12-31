--TEST--
A native json OUTPUT that overflows after result sets drained without fetching rows is reported without publishing outputs
--DESCRIPTION--
When intermediate rows are never fetched, ODBC raises no 01004 and only the json output indicator (SQL_NO_TOTAL)
shows the overflow. The driver detects it from the indicator, raises a truncation error, and publishes neither the
json value nor its sibling output. For json, the bindParam maxLength is the capacity in UTF-16 code units, excluding
the terminator. The statement stays usable after the error.
--SKIPIF--
<?php $jsonRequirement = 'native'; require('skipif_json.inc'); ?>
--FILE--
<?php
require_once('MsCommon_mid-refactor.inc');

$conn = connect('', array(), PDO::ERRMODE_EXCEPTION, true);
$proc = 'pdo_json_out_overflow_undrained';
dropProc($conn, $proc);
// The json value is 104 UTF-16 units; two rowsets precede both output assignments.
$conn->exec("CREATE PROCEDURE $proc @j json OUTPUT, @k nvarchar(16) OUTPUT AS BEGIN SET NOCOUNT ON;
    SELECT 1 AS r1; SELECT 2 AS r2;
    SET @k = N'sib'; SET @j = CONCAT(N'[\"', REPLICATE(N'x', 100), N'\"]'); END");

$json = array(PDO::SQLSRV_PARAM_DECLARED_STR_TYPE => PDO::SQLSRV_PARAM_DECLARED_STR_TYPE_JSON,
    PDO::SQLSRV_PARAM_DECLARED_STR_LENGTH => PDO::SQLSRV_PARAM_DECLARED_STR_LENGTH_MAX);

try {
    $stmt = $conn->prepare("{CALL $proc (?, ?)}");
    $stmt->setAttribute(PDO::SQLSRV_ATTR_PARAM_METADATA, array(1 => $json));
    foreach (array(50 => 'far short', 103 => 'one unit short', 104 => 'exact fit') as $capacity => $label) {
        $out = 'old';
        $sibling = 'old';
        $stmt->bindParam(1, $out, PDO::PARAM_STR, $capacity);
        $stmt->bindParam(2, $sibling, PDO::PARAM_STR, 16);
        try {
            $stmt->execute();
            // Advance past every rowset without fetching any row.
            while ($stmt->nextRowset()) {
            }
            $stmt->closeCursor();
            echo "$label: ok ", strlen($out), ' ', substr($out, 0, 3), '... ', $sibling, "\n";
        } catch (PDOException $e) {
            $unchanged = ($out === 'old' && rtrim($sibling, "\0") === 'old');
            echo "$label: ", $e->errorInfo[0], ' ', $e->errorInfo[1], ' ', var_export($unchanged, true), "\n";
            $stmt->closeCursor();
        }
    }
    unset($stmt);
    var_dump((int) $conn->query('SELECT 1')->fetchColumn() === 1);
} finally {
    unset($stmt);
    dropProc($conn, $proc);
}
echo "Done\n";
?>
--EXPECT--
far short: IMSSP -54 true
one unit short: IMSSP -54 true
exact fit: ok 104 ["x... sib
bool(true)
Done
