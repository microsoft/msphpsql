--TEST--
Native json OUTPUT parameters are published only after completion, behind a zero-row DML count, and an overflow is reported once
--DESCRIPTION--
With NOCOUNT OFF, a zero-row UPDATE before a rowset makes execution return no result first, so outputs must wait for
the final drain: a fitting value is published then, and an overflowing one leaves every output at its bind-time value.
A fetched rowset followed by repeated draining reports the overflow once (-58), then past-the-end (-26).
--SKIPIF--
<?php $jsonRequirement = 'native'; require('skipif_json.inc'); ?>
--FILE--
<?php
require_once('MsCommon.inc');

$conn = connect(array('CharacterSet' => 'UTF-8'));
$proc = 'srv_json_out_deferred';
$log = 'srv_json_out_deferred_log';
dropProc($conn, $proc);
dropTable($conn, $log);
sqlsrv_query($conn, "CREATE TABLE $log (a int)");
// The json value is 104 UTF-16 units.
$sql = "CREATE PROCEDURE $proc @j json OUTPUT, @k nvarchar(16) OUTPUT AS BEGIN SET NOCOUNT OFF;
    UPDATE $log SET a = 1 WHERE 1 = 0; SELECT 1 AS r UNION ALL SELECT 2;
    SET @k = N'sib'; SET @j = CONCAT(N'[\"', REPLICATE(N'x', 100), N'\"]'); END";
if (!sqlsrv_query($conn, $sql)) {
    die(print_r(sqlsrv_errors(), true));
}

function show($label, $j, $k)
{
    echo "$label: j=", strlen($j) > 10 ? substr($j, 0, 4) . '...' . strlen($j) : var_export($j, true), ' k=', var_export(rtrim($k, "\0"), true), "\n";
}

try {
    foreach (array(104 => false, 50 => false, 51 => true) as $capacity => $fetchRows) {
        $j = $k = 'old';
        $stmt = sqlsrv_query($conn, "{CALL $proc (?, ?)}", array(
            array(&$j, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_JSON($capacity)),
            array(&$k, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR(16)))) or die(print_r(sqlsrv_errors(), true));
        show("$capacity after execute", $j, $k);
        $results = array();
        do {
            while ($fetchRows && sqlsrv_num_fields($stmt) > 0 && sqlsrv_fetch($stmt) === true);
            $next = sqlsrv_next_result($stmt);
            $results[] = $next === false ? sqlsrv_errors()[0]['code'] : var_export($next, true);
        } while ($next !== null && count($results) < 3);
        echo "$capacity next: ", implode(' ', $results), "\n";
        show("$capacity after drain", $j, $k);
        sqlsrv_free_stmt($stmt);
    }} finally {
    dropProc($conn, $proc);
    dropTable($conn, $log);
    sqlsrv_close($conn);
}
echo "Done\n";
?>
--EXPECT--
104 after execute: j='old' k='old'
104 next: true NULL
104 after drain: j=["xx...104 k='sib'
50 after execute: j='old' k='old'
50 next: true -58 -26
50 after drain: j='old' k='old'
51 after execute: j='old' k='old'
51 next: true -58 -26
51 after drain: j='old' k='old'
Done
