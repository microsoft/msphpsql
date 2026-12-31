--TEST--
SQLSRV native json OUT and INOUT stored procedure parameter capacities above 4000 UTF-16 units
--SKIPIF--
<?php
if (PHP_INT_SIZE !== 8) {
    die("skip large json capacities require a 64-bit build");
}
$jsonRequirement = 'native';
require('skipif_json.inc');
?>
--FILE--
<?php
require_once('MsCommon.inc');

$conn = connect(array('CharacterSet' => 'UTF-8'));
$proc = 'srv_json_output_param_large';
dropProc($conn, $proc);
$sql = "CREATE PROCEDURE $proc @n int, @j json OUTPUT AS BEGIN SET NOCOUNT ON;
    IF @n = 0 SET @j = JSON_MODIFY(@j, '$.e', 1);
    ELSE SET @j = CONCAT(N'[\"', REPLICATE(CONVERT(nvarchar(max), N'x'), @n - 4), N'\"]');
    END";
if (!sqlsrv_query($conn, $sql)) {
    die(print_r(sqlsrv_errors(), true));
}

function runLargeProc($conn, $label, $units, $dir, $capacity, $value, $expected)
{
    global $proc;
    $original = $value;
    $stmt = sqlsrv_query($conn, "{CALL $proc (?, ?)}", array($units,
        array(&$value, $dir, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_JSON($capacity))));
    if ($stmt === false) {
        $error = sqlsrv_errors()[0];
        echo "$label: $error[SQLSTATE] $error[code] ", $value === $original ? 'unchanged' : 'changed', "\n";
        return;
    }
    sqlsrv_free_stmt($stmt);
    echo "$label: ", $value === $expected ? 'matched' : 'incorrect output', "\n";
}

try {
    foreach (array(4001, 100000) as $size) {
        $expected = '["' . str_repeat('x', $size - 4) . '"]';
        runLargeProc($conn, "OUT $size exact fit", $size, SQLSRV_PARAM_OUT, $size, 'old', $expected);
        runLargeProc($conn, "OUT $size one unit short", $size, SQLSRV_PARAM_OUT, $size - 1, 'old', null);
    }
    $input = '{"a":"' . str_repeat('y', 4992) . '"}';
    runLargeProc($conn, 'INOUT exact fit', 0, SQLSRV_PARAM_INOUT, 5006, $input, substr($input, 0, -1) . ',"e":1}');
    runLargeProc($conn, 'INOUT input too long', 0, SQLSRV_PARAM_INOUT, 4999, $input, null);

    // Input parameters still ignore the declared capacity when binding to ODBC.
    $value = '["' . str_repeat('x', 4996) . '"]';
    $stmt = sqlsrv_query($conn, 'SELECT CONVERT(nvarchar(max), ?)',
        array(array($value, SQLSRV_PARAM_IN, null, SQLSRV_SQLTYPE_JSON(4001))));
    echo 'input 5000 as JSON(4001): ', $stmt !== false && sqlsrv_fetch($stmt) &&
        sqlsrv_get_field($stmt, 0, SQLSRV_PHPTYPE_STRING('UTF-8')) === $value ? 'matched' : 'failed', "\n";
} finally {
    dropProc($conn, $proc);
    sqlsrv_close($conn);
}
?>
--EXPECT--
OUT 4001 exact fit: matched
OUT 4001 one unit short: 01004 0 unchanged
OUT 100000 exact fit: matched
OUT 100000 one unit short: 01004 0 unchanged
INOUT exact fit: matched
INOUT input too long: IMSSP -139 unchanged
input 5000 as JSON(4001): matched
