--TEST--
A native json OUTPUT that overflows after result sets drained without fetching rows is reported without publishing outputs
--DESCRIPTION--
When intermediate rows are never fetched, ODBC raises no 01004 and only the json output indicator (SQL_NO_TOTAL)
shows the overflow. The driver detects it from the indicator, raises a truncation error, and publishes neither the
json value nor its sibling output. SQLSRV_SQLTYPE_JSON(n) gives the capacity in UTF-16 code units.
--SKIPIF--
<?php $jsonRequirement = 'native'; require('skipif_json.inc'); ?>
--FILE--
<?php
require_once('MsCommon.inc');

$conn = connect();
$proc = 'srv_json_out_overflow_undrained';
dropProc($conn, $proc);
// The json value is 104 UTF-16 units; two rowsets precede both output assignments.
$sql = "CREATE PROCEDURE $proc @j json OUTPUT, @k nvarchar(16) OUTPUT AS BEGIN SET NOCOUNT ON;
    SELECT 1 AS r1; SELECT 2 AS r2;
    SET @k = N'sib'; SET @j = CONCAT(N'[\"', REPLICATE(N'x', 100), N'\"]'); END";
if (!sqlsrv_query($conn, $sql)) {
    die(print_r(sqlsrv_errors(), true));
}

try {
    foreach (array(50 => 'far short', 103 => 'one unit short', 104 => 'exact fit') as $capacity => $label) {
        $out = 'old';
        $sibling = 'old';
        $stmt = sqlsrv_query($conn, "{CALL $proc (?, ?)}", array(
            array(&$out, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_JSON($capacity)),
            array(&$sibling, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR(16))));
        if ($stmt === false) {
            die(print_r(sqlsrv_errors(), true));
        }
        // Advance past every rowset without fetching any row; false means an error, null the end.
        do {
            $next = sqlsrv_next_result($stmt);
        } while ($next === true);
        if ($next === false) {
            $errors = sqlsrv_errors();
            // The sibling keeps the NUL padding applied when it was bound, but not the server value.
            $unchanged = ($out === 'old' && rtrim($sibling, "\0") === 'old');
            echo "$label: ", $errors[0]['SQLSTATE'], ' ', $errors[0]['code'], ' ', var_export($unchanged, true), "\n";
        } else {
            echo "$label: ok ", strlen($out), ' ', substr($out, 0, 3), '... ', $sibling, "\n";
        }
        sqlsrv_free_stmt($stmt);
    }
    $stmt = sqlsrv_query($conn, 'SELECT 1');
    var_dump($stmt !== false && sqlsrv_fetch($stmt) && (int) sqlsrv_get_field($stmt, 0) === 1);
    sqlsrv_free_stmt($stmt);
} finally {
    dropProc($conn, $proc);
    sqlsrv_close($conn);
}
echo "Done\n";
?>
--EXPECT--
far short: IMSSP -58 true
one unit short: IMSSP -58 true
exact fit: ok 104 ["x... sib
bool(true)
Done
