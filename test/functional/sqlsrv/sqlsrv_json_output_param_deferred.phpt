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
dropProc($conn, $proc);
// The json value is 104 UTF-16 units.
sqlsrv_query($conn, "CREATE PROCEDURE $proc @j json OUTPUT, @k nvarchar(16) OUTPUT AS BEGIN SET NOCOUNT OFF;
    DECLARE @t TABLE (a int); UPDATE @t SET a = 1 WHERE 1 = 0; SELECT 1 AS r UNION ALL SELECT 2;
    SET @k = N'sib'; SET @j = CONCAT(N'[\"', REPLICATE(N'x', 100), N'\"]'); END") or die(print_r(sqlsrv_errors(), true));

function show($j, $k) { return 'j=' . (strlen($j) > 10 ? substr($j, 0, 4) . '...' . strlen($j) : var_export($j, true)) . ' k=' . var_export(rtrim($k, "\0"), true); }

foreach (array(104 => false, 50 => false, 51 => true) as $capacity => $fetchRows) {
    $j = $k = 'old';
    $stmt = sqlsrv_query($conn, "{CALL $proc (?, ?)}", array(
        array(&$j, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_JSON($capacity)),
        array(&$k, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR(16)))) or die(print_r(sqlsrv_errors(), true));
    $results = array(show($j, $k));
    do {
        while ($fetchRows && sqlsrv_num_fields($stmt) > 0 && sqlsrv_fetch($stmt) === true);
        $next = sqlsrv_next_result($stmt);
        $results[] = $next === false ? sqlsrv_errors()[0]['code'] : var_export($next, true);
    } while ($next !== null && count($results) < 4);
    echo "$capacity: ", implode(' ', $results), ' / ', show($j, $k), "\n";
    sqlsrv_free_stmt($stmt);
}
dropProc($conn, $proc);
sqlsrv_close($conn);
?>
--EXPECT--
104: j='old' k='old' true NULL / j=["xx...104 k='sib'
50: j='old' k='old' true -58 -26 / j='old' k='old'
51: j='old' k='old' true -58 -26 / j='old' k='old'