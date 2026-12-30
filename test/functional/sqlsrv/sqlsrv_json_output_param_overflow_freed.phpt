--TEST--
Freeing a statement with pending rowsets and an overflowing native json OUTPUT publishes no output and does not throw
--DESCRIPTION--
Statement cleanup drains pending results and finalizes outputs without raising errors. When a json output overflowed,
cleanup only logs it: neither the json value nor its sibling output is published, and the connection stays usable.
--SKIPIF--
<?php $jsonRequirement = 'native'; require('skipif_json.inc'); ?>
--FILE--
<?php
require_once('MsCommon.inc');

$conn = connect();
$proc = 'srv_json_out_overflow_freed';
dropProc($conn, $proc);
// The json value is 104 UTF-16 units; two rowsets precede both output assignments.
$sql = "CREATE PROCEDURE $proc @j json OUTPUT, @k nvarchar(16) OUTPUT AS BEGIN SET NOCOUNT ON;
    SELECT 1 AS r1; SELECT 2 AS r2;
    SET @k = N'sib'; SET @j = CONCAT(N'[\"', REPLICATE(N'x', 100), N'\"]'); END";
if (!sqlsrv_query($conn, $sql)) {
    die(print_r(sqlsrv_errors(), true));
}

try {
    $cases = array(array(50, 'free'), array(50, 'unset'), array(104, 'free'), array(104, 'unset'));
    foreach ($cases as list($capacity, $how)) {
        $out = 'old';
        $sibling = 'old';
        $stmt = sqlsrv_query($conn, "{CALL $proc (?, ?)}", array(
            array(&$out, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_JSON($capacity)),
            array(&$sibling, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR(16))));
        if ($stmt === false) {
            die(print_r(sqlsrv_errors(), true));
        }
        // Leave both rowsets pending.
        if ($how === 'free') {
            $freed = var_export(sqlsrv_free_stmt($stmt), true);
        } else {
            unset($stmt);
            $freed = 'unset';
        }
        // The sibling keeps the NUL padding applied when it was bound, but not the server value.
        $sibling = rtrim($sibling, "\0");
        echo "$capacity $how: $freed ", strlen($out), ' ', substr($out, 0, 3), " $sibling\n";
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
50 free: true 3 old old
50 unset: unset 3 old old
104 free: true 104 ["x sib
104 unset: unset 104 ["x sib
bool(true)
Done
