--TEST--
SQLSRV json OUT and INOUT bindings are validated and staged before the ODBC driver sees them
--DESCRIPTION--
Runs with any ODBC driver: the checks run while the parameter is staged, before SQLBindParameter, so a driver
without json support fails later (HY004) and a json-capable one reaches the server, both shown as "staged".
Covers OUT, INOUT strings in UTF-8, system and binary encodings, NULL and empty values, the capacity in UTF-16
code units (-139, also for strings over 4 bytes per unit), invalid UTF-8 (-40) and non-string INOUT values (-34).
--SKIPIF--
<?php require('skipif.inc'); ?>
--FILE--
<?php
require_once('MsCommon.inc');

$conn = connect(array('CharacterSet' => 'UTF-8'));
$utf8 = SQLSRV_PHPTYPE_STRING('UTF-8');
$cases = array(
    'OUT' => array(SQLSRV_PARAM_OUT, 'old', $utf8, 10),
    'INOUT utf-8' => array(SQLSRV_PARAM_INOUT, '{"a":1}', $utf8, 10),
    'INOUT surrogate pair, exact fit' => array(SQLSRV_PARAM_INOUT, "{\"u\":\"\u{e9}\u{1F600}\"}", $utf8, 11),
    'INOUT system encoding' => array(SQLSRV_PARAM_INOUT, '[1]', SQLSRV_PHPTYPE_STRING(SQLSRV_ENC_CHAR), 10),
    'INOUT binary encoding' => array(SQLSRV_PARAM_INOUT, '[1]', SQLSRV_PHPTYPE_STRING(SQLSRV_ENC_BINARY), 10),
    'INOUT NULL' => array(SQLSRV_PARAM_INOUT, null, $utf8, 10),
    'INOUT empty' => array(SQLSRV_PARAM_INOUT, '', $utf8, 10),
    'INOUT one unit too long' => array(SQLSRV_PARAM_INOUT, "{\"u\":\"\u{e9}\u{1F600}\"}", $utf8, 10),
    'INOUT over 4 bytes per unit' => array(SQLSRV_PARAM_INOUT, str_repeat(' ', 42) . '[]', $utf8, 10),
    'INOUT system encoding too long' => array(SQLSRV_PARAM_INOUT, '[1,2,3,4,5]', SQLSRV_PHPTYPE_STRING(SQLSRV_ENC_CHAR), 10),
    'INOUT invalid UTF-8' => array(SQLSRV_PARAM_INOUT, "[\"\xFF\"]", $utf8, 10),
    'INOUT int' => array(SQLSRV_PARAM_INOUT, 5, $utf8, 10),
);
foreach ($cases as $label => list($direction, $value, $phptype, $size)) {
    $stmt = sqlsrv_query($conn, '{CALL srv_json_checks_missing_proc (?)}', array(array(&$value, $direction, $phptype, SQLSRV_SQLTYPE_JSON($size))));
    $errors = sqlsrv_errors();
    echo "$label: ", $stmt !== false || $errors[0]['SQLSTATE'] !== 'IMSSP' ? 'staged' : $errors[0]['code'], "\n";
}
sqlsrv_close($conn);
?>
--EXPECT--
OUT: staged
INOUT utf-8: staged
INOUT surrogate pair, exact fit: staged
INOUT system encoding: staged
INOUT binary encoding: staged
INOUT NULL: staged
INOUT empty: staged
INOUT one unit too long: -139
INOUT over 4 bytes per unit: -139
INOUT system encoding too long: -139
INOUT invalid UTF-8: -40
INOUT int: -34
