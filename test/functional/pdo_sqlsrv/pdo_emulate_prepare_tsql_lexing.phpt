--TEST--
Prepared statements locate placeholders using T-SQL lexical rules
--DESCRIPTION--
With PDO::ATTR_EMULATE_PREPARES, markers inside nested block comments, line comments (ended by CR
or LF), strings, and delimited identifiers are not parameters. Only the remaining markers are bound,
and bound values remain literals. The SQL sent to the server is checked with debugDumpParams()
because the ODBC driver may reject marker characters that SQL Server treats as comment text.
Native prepares rewrite only the remaining named markers to positional ones, in order. Direct queries
locate their markers again when the statement encoding changes after prepare.
--ENV--
PHPT_EXEC=true
--SKIPIF--
<?php require('skipif.inc'); ?>
--FILE--
<?php
require_once('MsCommon.inc');

function sentSql($stmt)
{
    ob_start();
    $stmt->debugDumpParams();
    $dump = ob_get_clean();
    if (!preg_match('/^Sent SQL: \[\d+\] (.*?)\r?\nParams:/ms', $dump, $matches)) {
        return "no substitution:\n$dump";
    }
    return str_replace("\r", '\r', $matches[1]);
}

function substitute($conn, $sql, $params, $options)
{
    $stmt = $conn->prepare($sql, $options);
    try {
        $stmt->execute($params);
    } catch (PDOException $e) {
        // markers left in comment text may be rejected by the ODBC driver
    }
    echo sentSql($stmt) . "\n";
}

$conn = connect();
$emulate = array(PDO::ATTR_EMULATE_PREPARES => true);
$system = array(PDO::ATTR_EMULATE_PREPARES => true, PDO::SQLSRV_ATTR_ENCODING => PDO::SQLSRV_ENCODING_SYSTEM);
$value = "a*/ ] 'b";

// positional markers in a nested comment, a delimited identifier, a string and a line comment
substitute($conn, "SELECT ? AS [col?], '?' AS q /* outer /* inner */ AND n = ? */ -- ?", array($value), $emulate);

// other lexical forms, with UTF-8 and system encoded query text
$edge = "SELECT [a]]?], \"b\"\"?\", x::y, ?? , 5-3/1, t:a, a : b, ? -- ?\r? [x ?";
substitute($conn, $edge, array('1', '2'), $emulate);
substitute($conn, $edge, array('1', '2'), $system);

// named markers in comments need no values
$stmt = $conn->prepare("SELECT :p AS [c:x], ':q' AS q /* outer /* inner */ AND n = :r */ -- :s", $emulate);
$stmt->execute(array(':p' => $value));
var_dump($stmt->fetch(PDO::FETCH_ASSOC));

// a line comment ends at a carriage return as well as a line feed
$stmt = $conn->prepare("SELECT :a AS a -- :x\r, :b AS b", $emulate);
$stmt->execute(array(':a' => 'x', ':b' => 'y'));
var_dump($stmt->fetch(PDO::FETCH_ASSOC));

// binary binding still applies after the statement encoding changes
$stmt = $conn->prepare("SELECT ? AS a, ? AS b", $emulate);
$stmt->setAttribute(PDO::SQLSRV_ATTR_ENCODING, PDO::SQLSRV_ENCODING_SYSTEM);
$text = 'x';
$binary = 'AB';
$stmt->bindParam(1, $text, PDO::PARAM_STR);
$stmt->bindParam(2, $binary, PDO::PARAM_LOB, 0, PDO::SQLSRV_ENCODING_BINARY);
$stmt->execute();
echo sentSql($stmt) . "\n";
var_dump($stmt->fetch(PDO::FETCH_ASSOC));

// native prepares rewrite only the named markers outside comments and identifiers, in query order
$native = array(PDO::ATTR_EMULATE_PREPARES => false);
$stmt = $conn->prepare("SELECT :b AS [col :x], :a AS a, ':q' AS q /* outer /* inner */ :r */ -- :t\n, :c AS c", $native);
$stmt->execute(array(':a' => '1', ':c' => '3', ':b' => '2'));
var_dump($stmt->fetch(PDO::FETCH_ASSOC));

// direct queries locate their markers again when the statement encoding changes after prepare
$direct = array(PDO::SQLSRV_ATTR_DIRECT_QUERY => true);
$stmt = $conn->prepare("SELECT :b AS b, :a AS a /* :c */", $direct);
$stmt->setAttribute(PDO::SQLSRV_ATTR_PARAM_METADATA, array('a' => array(
    PDO::SQLSRV_PARAM_DECLARED_STR_TYPE => PDO::SQLSRV_PARAM_DECLARED_STR_TYPE_VARCHAR,
    PDO::SQLSRV_PARAM_DECLARED_STR_LENGTH => 1)));
$stmt->bindValue(':a', '1');
$stmt->setAttribute(PDO::SQLSRV_ATTR_ENCODING, PDO::SQLSRV_ENCODING_SYSTEM);
$stmt->bindValue(':b', '2');
$stmt->execute();
var_dump($stmt->fetch(PDO::FETCH_NUM));
$stmt = $conn->prepare("SELECT ? AS a", $direct);
$stmt->setAttribute(PDO::SQLSRV_ATTR_PARAM_METADATA, array(1 => array(
    PDO::SQLSRV_PARAM_DECLARED_STR_TYPE => PDO::SQLSRV_PARAM_DECLARED_STR_TYPE_VARCHAR,
    PDO::SQLSRV_PARAM_DECLARED_STR_LENGTH => 1)));
$stmt->setAttribute(PDO::SQLSRV_ATTR_ENCODING, PDO::SQLSRV_ENCODING_SYSTEM);
var_dump($stmt->getAttribute(PDO::SQLSRV_ATTR_PARAM_METADATA) === array(1 => array(
    PDO::SQLSRV_PARAM_DECLARED_STR_TYPE => PDO::SQLSRV_PARAM_DECLARED_STR_TYPE_VARCHAR,
    PDO::SQLSRV_PARAM_DECLARED_STR_LENGTH => 1)));
$stmt->execute(array('x'));
var_dump($stmt->fetch(PDO::FETCH_NUM));

// a connection encoding change applies to its direct queries before PDO resolves parameter names
$stmt = $conn->prepare("SELECT :b AS b, :a AS a", $direct);
$stmt->bindValue(':a', '1');
$conn->setAttribute(PDO::SQLSRV_ATTR_ENCODING, PDO::SQLSRV_ENCODING_SYSTEM);
$stmt->bindValue(':b', '2');
$stmt->execute();
var_dump($stmt->fetch(PDO::FETCH_NUM));
$conn->setAttribute(PDO::SQLSRV_ATTR_ENCODING, PDO::SQLSRV_ENCODING_UTF8);

unset($stmt);
unset($conn);
echo "Done\n";
?>
--EXPECTF--
SELECT %r(N)?%r'a*/ ] ''b' AS [col?], '?' AS q /* outer /* inner */ AND n = ? */ -- ?
SELECT [a]]?], "b""?", x::y, ?? , 5-3/1, t:a, a : b, %r(N)?%r'1' -- ?\r%r(N)?%r'2' [x ?
SELECT [a]]?], "b""?", x::y, ?? , 5-3/1, t:a, a : b, '1' -- ?\r'2' [x ?
array(2) {
  ["c:x"]=>
  string(8) "a*/ ] 'b"
  ["q"]=>
  string(2) ":q"
}
array(2) {
  ["a"]=>
  string(1) "x"
  ["b"]=>
  string(1) "y"
}
SELECT 'x' AS a, 0x4142 AS b
array(2) {
  ["a"]=>
  string(1) "x"
  ["b"]=>
  string(2) "AB"
}
array(4) {
  ["col :x"]=>
  string(1) "2"
  ["a"]=>
  string(1) "1"
  ["q"]=>
  string(2) ":q"
  ["c"]=>
  string(1) "3"
}
array(2) {
  [0]=>
  string(1) "2"
  [1]=>
  string(1) "1"
}
bool(true)
array(1) {
  [0]=>
  string(1) "x"
}
array(2) {
  [0]=>
  string(1) "2"
  [1]=>
  string(1) "1"
}
Done
