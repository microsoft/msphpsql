--TEST--
SQLSRV_SQLTYPE_JSON constant and SQLSRV_SQLTYPE_JSON(n) encoding and size validation
--DESCRIPTION--
The size of SQLSRV_SQLTYPE_JSON(n) is in UTF-16 code units and is validated like
SQLSRV_SQLTYPE_NVARCHAR(n). Invalid sizes are rejected before binding, and json
output parameters are rejected in both forms, so no json-capable server or driver is needed.
--SKIPIF--
<?php require('skipif.inc'); ?>
--FILE--
<?php
require_once('MsCommon.inc');

function decode($sqltype)
{
    $type = $sqltype & 0x1FF;
    $size = ($sqltype >> 9) & 0x3FFF;
    return array($type >= 0x100 ? $type - 0x200 : $type, $size >= 0x2000 ? $size - 0x4000 : $size);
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

$conn = connect();
$value = '{"a":1}';
foreach (array(0, 4001, 8000, -5, '4294967297', 'abc') as $size) {
    $stmt = sqlsrv_query($conn, "SELECT ?", array(array($value, SQLSRV_PARAM_IN, null, SQLSRV_SQLTYPE_JSON($size))));
    $errors = sqlsrv_errors();
    echo "SQLSRV_SQLTYPE_JSON(", var_export($size, true), "): ", $stmt === false ? $errors[0]['code'] . ' ' . $errors[0]['message'] : 'ACCEPTED', "\n";
}

$out = '';
foreach (array('SQLSRV_SQLTYPE_JSON' => SQLSRV_SQLTYPE_JSON, 'SQLSRV_SQLTYPE_JSON(100)' => SQLSRV_SQLTYPE_JSON(100)) as $label => $sqltype) {
    foreach (array('output' => SQLSRV_PARAM_OUT, 'input/output' => SQLSRV_PARAM_INOUT) as $direction => $param) {
        $stmt = sqlsrv_query($conn, "SELECT 1", array(array(&$out, $param, null, $sqltype)));
        $errors = sqlsrv_errors();
        echo "$label $direction: ", $stmt === false ? $errors[0]['code'] : 'ACCEPTED', "\n";
    }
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
SQLSRV_SQLTYPE_JSON(0): -31 An invalid size or precision for parameter 1 was specified.
SQLSRV_SQLTYPE_JSON(4001): -31 An invalid size or precision for parameter 1 was specified.
SQLSRV_SQLTYPE_JSON(8000): -31 An invalid size or precision for parameter 1 was specified.
SQLSRV_SQLTYPE_JSON(-5): -31 An invalid size or precision for parameter 1 was specified.
SQLSRV_SQLTYPE_JSON('4294967297'): -31 An invalid size or precision for parameter 1 was specified.
SQLSRV_SQLTYPE_JSON('abc'): -31 An invalid size or precision for parameter 1 was specified.
SQLSRV_SQLTYPE_JSON output: -136
SQLSRV_SQLTYPE_JSON input/output: -136
SQLSRV_SQLTYPE_JSON(100) output: -136
SQLSRV_SQLTYPE_JSON(100) input/output: -136
