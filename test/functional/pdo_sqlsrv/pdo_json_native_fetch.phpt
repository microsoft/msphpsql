--TEST--
PDO_SQLSRV native json columns, declared json input parameters and column metadata
--DESCRIPTION--
Runs only when the ODBC driver describes json columns as the native json type.
Covers getColumnMeta, default string and NULL fetch with forward-only and buffered
cursors, LOB streams, the PDO::SQLSRV_PARAM_DECLARED_STR_TYPE_JSON declaration on a
binding or the statement, statement reuse after a server rejection, and rejected
declarations.
--SKIPIF--
<?php $jsonRequirement = 'native'; require('skipif_json.inc'); ?>
--FILE--
<?php
require_once('MsCommon_mid-refactor.inc');

$conn = connect('', array(), PDO::ERRMODE_EXCEPTION, true);
$table = 'pdo_json_native';
dropTable($conn, $table);
$conn->exec("CREATE TABLE $table (id int, j json, seq int IDENTITY(1,1))");

$stmt = $conn->query("SELECT j, CAST(j AS nvarchar(max)) AS c, (SELECT 1 AS a FOR JSON PATH) AS f FROM $table");
foreach (array(0, 1, 2) as $column) {
    $meta = $stmt->getColumnMeta($column);
    echo $meta['name'], ": decl_type ", $meta['sqlsrv:decl_type'], ", native_type ", $meta['native_type'], ", pdo_type ", $meta['pdo_type'], ", len ", $meta['len'], "\n";
}
unset($stmt);

$unicode = "{\"name\":\"h\u{e9}llo \u{65E5}\u{672C} \u{1F642}\",\"n\":[1,2,3]}";
$large = '{"s":"' . str_repeat('x', 9000) . "\u{1F642}" . '"}';
$json = array(PDO::SQLSRV_PARAM_DECLARED_STR_TYPE => PDO::SQLSRV_PARAM_DECLARED_STR_TYPE_JSON,
              PDO::SQLSRV_PARAM_DECLARED_STR_LENGTH => PDO::SQLSRV_PARAM_DECLARED_STR_LENGTH_MAX);

$insert = $conn->prepare("INSERT INTO $table (id, j) VALUES (?, ?)");
// default PDO::PARAM_STR binding into a json column still works
$insert->execute(array(1, $unicode));
$id = 2;
$value = $unicode;
$insert->bindParam(1, $id, PDO::PARAM_INT);
$insert->bindParam(2, $value, PDO::PARAM_STR, 0, $json);
$insert->execute();
$id = 3;
$null = null;
$insert->bindParam(2, $null, PDO::PARAM_NULL, 0, $json);
$insert->execute();
$id = 4;
$value = $large;
$insert->bindParam(2, $value, PDO::PARAM_STR, 0, $json);
$insert->execute();
$id = 5;
$value = '{"system":true}';
$insert->bindParam(2, $value, PDO::PARAM_STR, 0, $json + array(PDO::SQLSRV_ATTR_ENCODING => PDO::SQLSRV_ENCODING_SYSTEM));
$insert->execute();
$expected = array(1 => $unicode, 2 => $unicode, 3 => null, 4 => $large, 5 => '{"system":true}');

$cursors = array('forward' => array(),
                 'buffered' => array(PDO::ATTR_CURSOR => PDO::CURSOR_SCROLL, PDO::SQLSRV_ATTR_CURSOR_SCROLL_TYPE => PDO::SQLSRV_CURSOR_BUFFERED));
foreach ($cursors as $mode => $options) {
    $stmt = $conn->prepare("SELECT id, j FROM $table ORDER BY id", $options);
    $stmt->execute();
    $count = 0;
    foreach ($stmt->fetchAll(PDO::FETCH_NUM) as $row) {
        if ($row[1] !== $expected[$row[0]]) {
            die("FAILED: $mode fetch of row {$row[0]}\n");
        }
        $count++;
    }
    echo "$mode fetch: $count rows exact\n";
}

$stmt = $conn->query("SELECT j FROM $table WHERE id = 4");
$stmt->bindColumn(1, $lob, PDO::PARAM_LOB);
$stmt->fetch(PDO::FETCH_BOUND);
echo "LOB stream: ", is_resource($lob) && stream_get_contents($lob) === $large ? 'exact' : 'DIFFERENT', "\n";
unset($stmt);

// statement-level declaration and reuse after server rejections
$stmt = $conn->prepare("INSERT INTO $table (id, j) VALUES (10, ?)");
$stmt->setAttribute(PDO::SQLSRV_ATTR_PARAM_METADATA, array(1 => $json));
echo "declared metadata: ", $stmt->getAttribute(PDO::SQLSRV_ATTR_PARAM_METADATA) === array(1 => $json) ? 'round trip' : 'DIFFERENT', "\n";
foreach (array('{"step":1}', 'not json', '42', '[2]', null) as $value) {
    try {
        $stmt->execute(array($value));
        echo "execute ", var_export($value, true), ": ok\n";
    } catch (PDOException $e) {
        echo "execute ", var_export($value, true), ": ", $e->errorInfo[0], "/", $e->errorInfo[1], "\n";
    }
}
$stored = array();
foreach ($conn->query("SELECT j FROM $table WHERE id = 10 ORDER BY seq")->fetchAll(PDO::FETCH_COLUMN) as $value) {
    $stored[] = var_export($value, true);
}
echo "stored: ", implode(' ', $stored), "\n";

// json declarations are MAX-only, input-only string declarations
foreach (array(1, 100, 8000) as $length) {
    try {
        $stmt = $conn->prepare("SELECT ?");
        $stmt->setAttribute(PDO::SQLSRV_ATTR_PARAM_METADATA,
            array(1 => array(PDO::SQLSRV_PARAM_DECLARED_STR_TYPE => PDO::SQLSRV_PARAM_DECLARED_STR_TYPE_JSON,
                             PDO::SQLSRV_PARAM_DECLARED_STR_LENGTH => $length)));
        echo "length $length: ACCEPTED\n";
    } catch (PDOException $e) {
        echo "length $length: ", $e->errorInfo[1], "\n";
    }
}
foreach (array('output' => PDO::PARAM_STR, 'input/output' => PDO::PARAM_STR | PDO::PARAM_INPUT_OUTPUT) as $direction => $type) {
    $value = '{}';
    try {
        $stmt = $conn->prepare("SELECT ?");
        $stmt->bindParam(1, $value, $type, 100, $json);
        $stmt->execute();
        echo "$direction: ACCEPTED\n";
    } catch (PDOException $e) {
        echo "$direction: ", $e->errorInfo[1], "\n";
    }
}

dropTable($conn, $table);
unset($stmt);
unset($conn);
?>
--EXPECT--
j: decl_type json, native_type string, pdo_type 2, len 0
c: decl_type nvarchar, native_type string, pdo_type 2, len 0
f: decl_type nvarchar, native_type string, pdo_type 2, len 0
forward fetch: 5 rows exact
buffered fetch: 5 rows exact
LOB stream: exact
declared metadata: round trip
execute '{"step":1}': ok
execute 'not json': 42000/13609
execute '42': 42000/13609
execute '[2]': ok
execute NULL: ok
stored: '{"step":1}' '[2]' NULL
length 1: -108
length 100: -108
length 8000: -108
output: -115
input/output: -115
