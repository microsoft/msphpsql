--TEST--
Placeholders follow a statement encoding change made after prepare
--DESCRIPTION--
Requires Linux and an installed GBK/GB2312, Big5 or CP932 locale. The query uses a double-byte
character whose trail byte is '[', which opens a delimited identifier only when the query text is
read as UTF-8. Switching the statement to SQLSRV_ENCODING_SYSTEM therefore reveals the markers after
it: an emulated prepare must quote the revealed marker with its own binding, and a direct query must
rebuild its named marker positions so that the revealed marker can be bound. A change that would move
a positional binding or declaration to another marker is rejected, and an emulated execution that can
no longer locate its markers stops before any SQL is sent.
--SKIPIF--
<?php
require('skipif_unix_ansitests.inc');
require(__DIR__ . '/../inc/command_text_encoding.inc');
if (commandTextLocale() === false) {
    die('skip requires Linux with an installed GBK/GB2312, Big5 or CP932 locale');
}
?>
--FILE--
<?php
require_once('MsCommon.inc');
require(__DIR__ . '/../inc/command_text_encoding.inc');
checkCommandText(commandTextLocale() !== false, 'Legacy locale unavailable');

$locale = setlocale(LC_CTYPE, 0);
if (preg_match('/\.(BIG5|CP950)$/i', $locale)) {
    $char = "\xA4\x5B";
} elseif (preg_match('/\.CP932$/i', $locale)) {
    $char = "\x8E\x5B";
} else {
    $char = "\x81\x5B";
}
$alias = "a$char";

function sentSql($stmt, $char)
{
    ob_start();
    $stmt->debugDumpParams();
    $dump = ob_get_clean();
    if (!preg_match('/^Sent SQL: \[\d+\] (.*?)\r?\nParams:/ms', $dump, $matches)) {
        return false;
    }
    return str_replace($char, '<c>', $matches[1]);
}

$conn = connect();

// emulated: the revealed marker keeps its binary binding
$stmt = $conn->prepare("SELECT ? AS $alias, ? AS b", array(PDO::ATTR_EMULATE_PREPARES => true));
$stmt->setAttribute(PDO::SQLSRV_ATTR_ENCODING, PDO::SQLSRV_ENCODING_SYSTEM);
$text = 'x';
$binary = 'AB';
$stmt->bindParam(1, $text, PDO::PARAM_STR);
$stmt->bindParam(2, $binary, PDO::PARAM_LOB, 0, PDO::SQLSRV_ENCODING_BINARY);
$stmt->execute();
echo sentSql($stmt, $char) . "\n";
var_dump($stmt->fetch(PDO::FETCH_NUM));

// direct query: the revealed :b can be bound, and the bound :a and its declaration move to its new position
$declaration = array(PDO::SQLSRV_PARAM_DECLARED_STR_TYPE => PDO::SQLSRV_PARAM_DECLARED_STR_TYPE_VARCHAR,
    PDO::SQLSRV_PARAM_DECLARED_STR_LENGTH => 1);
$stmt = $conn->prepare("SELECT 1 AS $alias, :b AS b, 2 AS [c], :a AS a", array(PDO::SQLSRV_ATTR_DIRECT_QUERY => true));
$stmt->setAttribute(PDO::SQLSRV_ATTR_PARAM_METADATA, array('a' => $declaration));
$stmt->bindValue(':a', 'A');
$stmt->setAttribute(PDO::SQLSRV_ATTR_ENCODING, PDO::SQLSRV_ENCODING_SYSTEM);
var_dump($stmt->getAttribute(PDO::SQLSRV_ATTR_PARAM_METADATA) === array(2 => $declaration));
$stmt->bindValue(':b', 'BBB');
$stmt->execute();
var_dump($stmt->fetch(PDO::FETCH_NUM));

// hiding a bound marker again is rejected and keeps the current encoding
try {
    $stmt->setAttribute(PDO::SQLSRV_ATTR_ENCODING, PDO::SQLSRV_ENCODING_UTF8);
    echo "encoding changed\n";
} catch (PDOException $e) {
    echo $e->getMessage() . "\n";
}
var_dump($stmt->getAttribute(PDO::SQLSRV_ATTR_ENCODING) === PDO::SQLSRV_ENCODING_SYSTEM);
$stmt->execute();
var_dump($stmt->fetch(PDO::FETCH_NUM));

// direct query: a change that would move a positional binding or declaration to another marker is rejected
$positional = "SELECT 1 AS $alias, ? AS b, 2 AS [c], ? AS a";
$stmt = $conn->prepare($positional, array(PDO::SQLSRV_ATTR_DIRECT_QUERY => true));
$stmt->bindValue(1, 'A');
try {
    $stmt->setAttribute(PDO::SQLSRV_ATTR_ENCODING, PDO::SQLSRV_ENCODING_SYSTEM);
    echo "encoding changed\n";
} catch (PDOException $e) {
    echo $e->getMessage() . "\n";
}
$stmt = $conn->prepare($positional, array(PDO::SQLSRV_ATTR_DIRECT_QUERY => true));
$stmt->setAttribute(PDO::SQLSRV_ATTR_PARAM_METADATA, array(1 => $declaration));
try {
    $stmt->setAttribute(PDO::SQLSRV_ATTR_ENCODING, PDO::SQLSRV_ENCODING_SYSTEM);
    echo "encoding changed\n";
} catch (PDOException $e) {
    echo $e->getMessage() . "\n";
}

// direct query: a positional binding whose marker stays in place is kept
$stmt = $conn->prepare("SELECT ? AS x, 1 AS $alias, ? AS b, 2 AS [c]", array(PDO::SQLSRV_ATTR_DIRECT_QUERY => true));
$stmt->bindValue(1, 'X');
$stmt->setAttribute(PDO::SQLSRV_ATTR_ENCODING, PDO::SQLSRV_ENCODING_SYSTEM);
$stmt->bindValue(2, 'B');
$stmt->execute();
var_dump($stmt->fetch(PDO::FETCH_NUM));

// emulated: a revealed marker followed by '=' stops the execution before any SQL is sent
$stmt = $conn->prepare("SELECT ? AS $alias, 1 AS b WHERE ? = [c]", array(PDO::ATTR_EMULATE_PREPARES => true));
$stmt->setAttribute(PDO::SQLSRV_ATTR_ENCODING, PDO::SQLSRV_ENCODING_SYSTEM);
try {
    $stmt->execute(array('x', 'y'));
    echo "executed\n";
} catch (PDOException $e) {
    echo $e->getMessage() . "\n";
}
echo sentSql($stmt, $char) === false ? "no SQL sent\n" : "SQL sent\n";
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
var_dump($stmt->execute(array('x', 'y')));
echo implode(' ', $stmt->errorInfo()) . "\n";
echo sentSql($stmt, $char) === false ? "no SQL sent\n" : "SQL sent\n";
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// a connection encoding change applies before PDO resolves the newly visible name
$stmt = $conn->prepare("SELECT 1 AS $alias, :b AS b, :a AS a", array(PDO::SQLSRV_ATTR_DIRECT_QUERY => true));
$stmt->bindValue(':a', 'A');
$conn->setAttribute(PDO::SQLSRV_ATTR_ENCODING, PDO::SQLSRV_ENCODING_SYSTEM);
$stmt->bindValue(':b', 'B');
$stmt->execute();
var_dump($stmt->fetch(PDO::FETCH_NUM));

// a connection change that would hide a bound marker is rejected and keeps the connection encoding
try {
    $conn->setAttribute(PDO::SQLSRV_ATTR_ENCODING, PDO::SQLSRV_ENCODING_UTF8);
    echo "encoding changed\n";
} catch (PDOException $e) {
    echo $e->getMessage() . "\n";
}
var_dump($conn->getAttribute(PDO::SQLSRV_ATTR_ENCODING) === PDO::SQLSRV_ENCODING_SYSTEM);

unset($stmt);
unset($conn);
echo "Done\n";
?>
--EXPECT--
SELECT 'x' AS a<c>, 0x4142 AS b
array(2) {
  [0]=>
  string(1) "x"
  [1]=>
  string(2) "AB"
}
bool(true)
array(4) {
  [0]=>
  string(1) "1"
  [1]=>
  string(3) "BBB"
  [2]=>
  string(1) "2"
  [3]=>
  string(1) "A"
}
SQLSTATE[IMSSP]: An error occurred substituting the named parameters.
bool(true)
array(4) {
  [0]=>
  string(1) "1"
  [1]=>
  string(3) "BBB"
  [2]=>
  string(1) "2"
  [3]=>
  string(1) "A"
}
SQLSTATE[IMSSP]: An error occurred substituting the named parameters.
SQLSTATE[IMSSP]: An error occurred substituting the named parameters.
array(4) {
  [0]=>
  string(1) "X"
  [1]=>
  string(1) "1"
  [2]=>
  string(1) "B"
  [3]=>
  string(1) "2"
}
SQLSTATE[IMSSP]: Statement with emulate prepare on does not support output or input_output parameters.
no SQL sent
bool(false)
IMSSP -72 Statement with emulate prepare on does not support output or input_output parameters.
no SQL sent
array(3) {
  [0]=>
  string(1) "1"
  [1]=>
  string(1) "B"
  [2]=>
  string(1) "A"
}
SQLSTATE[IMSSP]: An error occurred substituting the named parameters.
bool(true)
Done
