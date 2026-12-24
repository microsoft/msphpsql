--TEST--
PDO::prepare accepts buffered cursor options in either array order
--SKIPIF--
<?php require('skipif_mid-refactor.inc'); ?>
--FILE--
<?php
require_once('MsCommon_mid-refactor.inc');

$conn = connect('', [], PDO::ERRMODE_EXCEPTION, true);
$options = [
    PDO::ATTR_CURSOR => PDO::CURSOR_SCROLL,
    PDO::SQLSRV_ATTR_CURSOR_SCROLL_TYPE => PDO::SQLSRV_CURSOR_BUFFERED,
];

foreach ([false, true] as $emulate) {
    $conn->setAttribute(PDO::ATTR_EMULATE_PREPARES, $emulate);

    foreach ([$options, array_reverse($options, true)] as $cursorOptions) {
        $stmt = $conn->prepare('SELECT 1', $cursorOptions);
        $stmt->execute();

        if ($stmt->getAttribute(PDO::SQLSRV_ATTR_CURSOR_SCROLL_TYPE) !== PDO::SQLSRV_CURSOR_BUFFERED ||
            $stmt->rowCount() !== 1 ||
            $stmt->fetch(PDO::FETCH_NUM, PDO::FETCH_ORI_FIRST) !== ['1']) {
            throw new RuntimeException('Expected a buffered cursor with one row');
        }

        $stmt->closeCursor();
        echo "Buffered cursor works\n";
    }
}
?>
--EXPECT--
Buffered cursor works
Buffered cursor works
Buffered cursor works
Buffered cursor works
