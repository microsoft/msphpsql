--TEST--
Emulated prepares locate placeholders using T-SQL lexical rules
--DESCRIPTION--
With PDO::ATTR_EMULATE_PREPARES, markers inside nested block comments, line comments (ended by CR or LF), strings,
and delimited identifiers are not parameters. Only the remaining markers are bound, and bound
values remain literals.
--ENV--
PHPT_EXEC=true
--SKIPIF--
<?php require('skipif.inc'); ?>
--FILE--
<?php
require_once('MsCommon.inc');

$conn = connect();
$options = array(PDO::ATTR_EMULATE_PREPARES => true);
$value = "a*/ ] 'b";

$stmt = $conn->prepare("SELECT ? AS [col?], '?' AS q /* outer /* inner */ AND n = ? */ -- ?\n", $options);
$stmt->execute(array($value));
var_dump($stmt->fetch(PDO::FETCH_ASSOC));

$stmt = $conn->prepare("SELECT :p AS [c:x], ':q' AS q /* outer /* inner */ AND n = :r */ -- :s\n", $options);
$stmt->execute(array(':p' => $value));
var_dump($stmt->fetch(PDO::FETCH_ASSOC));

// a line comment ends at a carriage return as well as a line feed
$stmt = $conn->prepare("SELECT ? AS a -- ?\r, ? AS b", $options);
$stmt->execute(array('x', 'y'));
var_dump($stmt->fetch(PDO::FETCH_ASSOC));

unset($stmt);
unset($conn);
echo "Done\n";
?>
--EXPECT--
array(2) {
  ["col?"]=>
  string(8) "a*/ ] 'b"
  ["q"]=>
  string(1) "?"
}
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
Done