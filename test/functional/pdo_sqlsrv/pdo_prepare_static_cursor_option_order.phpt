--TEST--
PDO::prepare accepts static cursor options in either array order
--SKIPIF--
<?php require('skipif_mid-refactor.inc'); ?>
--FILE--
<?php
require_once('MsCommon_mid-refactor.inc');

$conn = connect('', [], PDO::ERRMODE_EXCEPTION, true);
$options = [
    PDO::ATTR_CURSOR => PDO::CURSOR_SCROLL,
    PDO::SQLSRV_ATTR_CURSOR_SCROLL_TYPE => PDO::SQLSRV_CURSOR_STATIC,
];

foreach ([false, true] as $emulate) {
    $conn->setAttribute(PDO::ATTR_EMULATE_PREPARES, $emulate);

    foreach ([$options, array_reverse($options, true)] as $cursorOptions) {
        $stmt = $conn->prepare('SELECT 1', $cursorOptions);
        $stmt->execute();

        if ($stmt->getAttribute(PDO::ATTR_CURSOR) !== PDO::CURSOR_SCROLL ||
            $stmt->getAttribute(PDO::SQLSRV_ATTR_CURSOR_SCROLL_TYPE) !== PDO::SQLSRV_CURSOR_STATIC ||
            $stmt->fetch(PDO::FETCH_NUM, PDO::FETCH_ORI_FIRST) !== ['1']) {
            throw new RuntimeException('Expected a static scroll cursor with one row');
        }

        $stmt->closeCursor();
        echo "Static cursor works\n";
    }
}
?>
--EXPECT--
Static cursor works
Static cursor works
Static cursor works
Static cursor works
