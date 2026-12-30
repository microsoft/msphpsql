--TEST--
JsonResultMode connection and statement options are validated and keep non-native JSON text unchanged
--DESCRIPTION--
JsonResultMode accepts only SQLSRV_JSON_RESULT_TEXT (default), SQLSRV_JSON_RESULT_ARRAY or
SQLSRV_JSON_RESULT_OBJECT as integers, both as a connection option and as a statement option.
Decoding applies only to native json columns, so JSON-looking nvarchar and varchar results
must be returned exactly as in text mode for every fetch API. Valid values passed by reference
are accepted, and null is rejected with the JsonResultMode error on both levels.
--SKIPIF--
<?php require('skipif.inc'); ?>
--FILE--
<?php
require_once('MsSetup.inc');
require_once('MsCommon.inc');

function printError()
{
    $errors = sqlsrv_errors();
    echo $errors[0]['SQLSTATE'], ' ', $errors[0]['code'], ': ', $errors[0]['message'], "\n";
}

var_dump(SQLSRV_JSON_RESULT_TEXT, SQLSRV_JSON_RESULT_ARRAY, SQLSRV_JSON_RESULT_OBJECT);

echo "-- invalid connection values --\n";
foreach ([3, -1, '1', true, 1.0, null] as $invalid) {
    $conn = connect(['JsonResultMode' => $invalid], false);
    var_dump($conn);
    printError();
}

echo "-- invalid statement values --\n";
$conn = connect(['JsonResultMode' => SQLSRV_JSON_RESULT_ARRAY]);
var_dump(sqlsrv_query($conn, 'SELECT 1', [], ['JsonResultMode' => 4]));
printError();
var_dump(sqlsrv_prepare($conn, 'SELECT 1', [], ['JsonResultMode' => 'object']));
printError();
var_dump(sqlsrv_query($conn, 'SELECT 1', [], ['JsonResultMode' => null]));
printError();
sqlsrv_close($conn);

echo "-- valid values by reference --\n";
$mode = SQLSRV_JSON_RESULT_OBJECT;
$conn = sqlsrv_connect($server, array_merge($connectionOptions, ['JsonResultMode' => &$mode]));
var_dump(is_resource($conn));
$stmtMode = SQLSRV_JSON_RESULT_ARRAY;
$stmt = sqlsrv_query($conn, 'SELECT 1', [], ['JsonResultMode' => &$stmtMode]);
var_dump(is_resource($stmt));
$bad = '2';
var_dump(sqlsrv_prepare($conn, 'SELECT 1', [], ['JsonResultMode' => &$bad]));
printError();
sqlsrv_close($conn);

$sql = "SELECT CAST(N'{\"a\":{},\"b\":[]}' AS nvarchar(max)) AS nv, CAST('[1,{\"c\":null}]' AS varchar(50)) AS v, " .
       "CAST(N'[{\"a\":1}]' AS nvarchar(4000)) AS nv4k, CAST(NULL AS nvarchar(10)) AS n";

function fetchJsonCases($connMode, $stmtOptions)
{
    global $sql;
    $conn = connect(['JsonResultMode' => $connMode, 'CharacterSet' => 'UTF-8']);
    $result = [];

    $stmt = sqlsrv_query($conn, $sql, [], $stmtOptions);
    $result['array'] = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_BOTH);

    $stmt = sqlsrv_query($conn, $sql, [], $stmtOptions);
    $result['object'] = get_object_vars(sqlsrv_fetch_object($stmt));

    $stmt = sqlsrv_query($conn, $sql, [], $stmtOptions + ['Scrollable' => SQLSRV_CURSOR_CLIENT_BUFFERED]);
    $result['buffered'] = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC);

    $stmt = sqlsrv_query($conn, $sql, [], $stmtOptions);
    sqlsrv_fetch($stmt);
    $result['get_field'] = [sqlsrv_get_field($stmt, 1), sqlsrv_get_field($stmt, 2, SQLSRV_PHPTYPE_STRING('UTF-8')), sqlsrv_get_field($stmt, 3)];

    sqlsrv_close($conn);
    return $result;
}

echo "-- non-native JSON text --\n";
$text = fetchJsonCases(SQLSRV_JSON_RESULT_TEXT, []);
var_dump($text['array']);
$same = true;
foreach ([[SQLSRV_JSON_RESULT_ARRAY, []], [SQLSRV_JSON_RESULT_OBJECT, []],
          [SQLSRV_JSON_RESULT_TEXT, ['JsonResultMode' => SQLSRV_JSON_RESULT_OBJECT]]] as $case) {
    if (fetchJsonCases($case[0], $case[1]) !== $text) {
        $same = false;
        echo "Different results for connection mode {$case[0]}\n";
    }
}
var_dump($same);
echo "Done\n";
?>
--EXPECT--
int(0)
int(1)
int(2)
-- invalid connection values --
bool(false)
IMSSP -141: Invalid value for JsonResultMode. Use SQLSRV_JSON_RESULT_TEXT, SQLSRV_JSON_RESULT_ARRAY or SQLSRV_JSON_RESULT_OBJECT.
bool(false)
IMSSP -141: Invalid value for JsonResultMode. Use SQLSRV_JSON_RESULT_TEXT, SQLSRV_JSON_RESULT_ARRAY or SQLSRV_JSON_RESULT_OBJECT.
bool(false)
IMSSP -141: Invalid value for JsonResultMode. Use SQLSRV_JSON_RESULT_TEXT, SQLSRV_JSON_RESULT_ARRAY or SQLSRV_JSON_RESULT_OBJECT.
bool(false)
IMSSP -141: Invalid value for JsonResultMode. Use SQLSRV_JSON_RESULT_TEXT, SQLSRV_JSON_RESULT_ARRAY or SQLSRV_JSON_RESULT_OBJECT.
bool(false)
IMSSP -141: Invalid value for JsonResultMode. Use SQLSRV_JSON_RESULT_TEXT, SQLSRV_JSON_RESULT_ARRAY or SQLSRV_JSON_RESULT_OBJECT.
bool(false)
IMSSP -141: Invalid value for JsonResultMode. Use SQLSRV_JSON_RESULT_TEXT, SQLSRV_JSON_RESULT_ARRAY or SQLSRV_JSON_RESULT_OBJECT.
-- invalid statement values --
bool(false)
IMSSP -141: Invalid value for JsonResultMode. Use SQLSRV_JSON_RESULT_TEXT, SQLSRV_JSON_RESULT_ARRAY or SQLSRV_JSON_RESULT_OBJECT.
bool(false)
IMSSP -141: Invalid value for JsonResultMode. Use SQLSRV_JSON_RESULT_TEXT, SQLSRV_JSON_RESULT_ARRAY or SQLSRV_JSON_RESULT_OBJECT.
bool(false)
IMSSP -141: Invalid value for JsonResultMode. Use SQLSRV_JSON_RESULT_TEXT, SQLSRV_JSON_RESULT_ARRAY or SQLSRV_JSON_RESULT_OBJECT.
-- valid values by reference --
bool(true)
bool(true)
bool(false)
IMSSP -141: Invalid value for JsonResultMode. Use SQLSRV_JSON_RESULT_TEXT, SQLSRV_JSON_RESULT_ARRAY or SQLSRV_JSON_RESULT_OBJECT.
-- non-native JSON text --
array(8) {
  [0]=>
  string(15) "{"a":{},"b":[]}"
  ["nv"]=>
  string(15) "{"a":{},"b":[]}"
  [1]=>
  string(14) "[1,{"c":null}]"
  ["v"]=>
  string(14) "[1,{"c":null}]"
  [2]=>
  string(9) "[{"a":1}]"
  ["nv4k"]=>
  string(9) "[{"a":1}]"
  [3]=>
  NULL
  ["n"]=>
  NULL
}
bool(true)
Done
