--TEST--
SQLSRV_SQLTYPE_JSON constant and SQLSRV_SQLTYPE_JSON(n) encoding and size validation
--DESCRIPTION--
The size of SQLSRV_SQLTYPE_JSON(n) is in UTF-16 code units and is validated like
SQLSRV_SQLTYPE_NVARCHAR(n) up to 4000; 64-bit builds also support sizes through
1073741822. Invalid sizes are rejected before binding. A json output
parameter needs a size and a string PHP type, and is rejected before binding without them,
so no json-capable server or driver is needed.
--SKIPIF--
<?php require('skipif.inc'); ?>
--INI--
memory_limit=256M
--FILE--
<?php
require_once('MsCommon.inc');

function decode($sqltype)
{
    $type = $sqltype & 0x1FF;
    $size = ($sqltype >> 9) & 0x3FFF;
    $size = $size >= 0x2000 ? $size - 0x4000 : $size;
    if ($size === 0 && PHP_INT_SIZE === 8) {
        $size = $sqltype >> 32;
    }
    return array($type >= 0x100 ? $type - 0x200 : $type, $size);
}

function show($label, $sqltype)
{
    list($type, $size) = decode($sqltype);
    echo "$label: type $type, size ", $size === -1 ? 'max' : $size, "\n";
}

echo "SQLSRV_SQLTYPE_JSON = ", SQLSRV_SQLTYPE_JSON, "\n";
show('SQLSRV_SQLTYPE_JSON', SQLSRV_SQLTYPE_JSON);
show('SQLSRV_SQLTYPE_JSON(1)', SQLSRV_SQLTYPE_JSON(1));
show('SQLSRV_SQLTYPE_JSON(4000)', SQLSRV_SQLTYPE_JSON(4000));
show("SQLSRV_SQLTYPE_JSON('max')", SQLSRV_SQLTYPE_JSON('max'));
show("SQLSRV_SQLTYPE_NVARCHAR(4000)", SQLSRV_SQLTYPE_NVARCHAR(4000));
foreach (array(4001, 100000, 1073741822) as $size) {
    list($type, $decoded) = decode(SQLSRV_SQLTYPE_JSON($size));
    $expected = PHP_INT_SIZE === 8 ? $size : -2;
    echo "SQLSRV_SQLTYPE_JSON($size): ", $type === -157 && $decoded === $expected ? 'ok' : "type $type, size $decoded", "\n";
}

$conn = connect();
$value = '{"a":1}';
foreach (array(0, -5, 1073741823, '4294967297', 'abc') as $size) {
    $stmt = sqlsrv_query($conn, "SELECT ?", array(array($value, SQLSRV_PARAM_IN, null, SQLSRV_SQLTYPE_JSON($size))));
    $errors = sqlsrv_errors();
    echo "SQLSRV_SQLTYPE_JSON(", var_export($size, true), "): ", $stmt === false ? $errors[0]['code'] . ' ' . $errors[0]['message'] : 'ACCEPTED', "\n";
}

$stmt = sqlsrv_query($conn, 'SELECT ?', array(array(&$value, SQLSRV_PARAM_OUT,
    SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_JSON(1073741822))));
$errors = sqlsrv_errors();
$expected = PHP_INT_SIZE === 8 ? -140 : -31;
echo 'Largest output capacity: ', $stmt === false && $errors[0]['code'] === $expected && $value === '{"a":1}' ? 'ok' : 'failed', "\n";

$out = '';
$cases = array('SQLSRV_SQLTYPE_JSON' => array(SQLSRV_SQLTYPE_JSON, null),
               "SQLSRV_SQLTYPE_JSON('max')" => array(SQLSRV_SQLTYPE_JSON('max'), null),
               'SQLSRV_SQLTYPE_JSON(100) as int' => array(SQLSRV_SQLTYPE_JSON(100), SQLSRV_PHPTYPE_INT));
foreach ($cases as $label => list($sqltype, $phptype)) {
    foreach (array('output' => SQLSRV_PARAM_OUT, 'input/output' => SQLSRV_PARAM_INOUT) as $direction => $param) {
        $stmt = sqlsrv_query($conn, "SELECT 1", array(array(&$out, $param, $phptype, $sqltype)));
        $errors = sqlsrv_errors();
        echo "$label $direction: ", $stmt === false ? $errors[0]['code'] : 'ACCEPTED', "\n";
    }
}
$types = array(SQLSRV_PHPTYPE_NULL, SQLSRV_PHPTYPE_DATETIME, SQLSRV_PHPTYPE_STREAM('UTF-8'), SQLSRV_PHPTYPE_TABLE);
foreach (array('output' => SQLSRV_PARAM_OUT, 'input/output' => SQLSRV_PARAM_INOUT) as $direction => $param) {
    $codes = array();
    foreach ($types as $phptype) {
        $stmt = sqlsrv_query($conn, "SELECT 1", array(array(&$out, $param, $phptype, SQLSRV_SQLTYPE_JSON(100))));
        $codes[] = $stmt === false ? sqlsrv_errors()[0]['code'] : 'ACCEPTED';
    }
    echo "null, datetime, stream, table $direction: ", implode(' ', $codes), "\n";
}

sqlsrv_close($conn);
?>
--EXPECT--
SQLSRV_SQLTYPE_JSON = -157
SQLSRV_SQLTYPE_JSON: type -157, size max
SQLSRV_SQLTYPE_JSON(1): type -157, size 1
SQLSRV_SQLTYPE_JSON(4000): type -157, size 4000
SQLSRV_SQLTYPE_JSON('max'): type -157, size max
SQLSRV_SQLTYPE_NVARCHAR(4000): type -9, size 4000
SQLSRV_SQLTYPE_JSON(4001): ok
SQLSRV_SQLTYPE_JSON(100000): ok
SQLSRV_SQLTYPE_JSON(1073741822): ok
SQLSRV_SQLTYPE_JSON(0): -31 An invalid size or precision for parameter 1 was specified.
SQLSRV_SQLTYPE_JSON(-5): -31 An invalid size or precision for parameter 1 was specified.
SQLSRV_SQLTYPE_JSON(1073741823): -31 An invalid size or precision for parameter 1 was specified.
SQLSRV_SQLTYPE_JSON('4294967297'): -31 An invalid size or precision for parameter 1 was specified.
SQLSRV_SQLTYPE_JSON('abc'): -31 An invalid size or precision for parameter 1 was specified.
Largest output capacity: ok
SQLSRV_SQLTYPE_JSON output: -31
SQLSRV_SQLTYPE_JSON input/output: -31
SQLSRV_SQLTYPE_JSON('max') output: -31
SQLSRV_SQLTYPE_JSON('max') input/output: -31
SQLSRV_SQLTYPE_JSON(100) as int output: -138
SQLSRV_SQLTYPE_JSON(100) as int input/output: -138
null, datetime, stream, table output: -138 -138 -138 -138
null, datetime, stream, table input/output: -138 -138 -138 -138
