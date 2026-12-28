--TEST--
PDO::prepare rejects forward-only cursor with a scroll subtype in either array order
--SKIPIF--
<?php require('skipif_mid-refactor.inc'); ?>
--FILE--
<?php
require_once('MsCommon_mid-refactor.inc');

$conn = connect('', [], PDO::ERRMODE_EXCEPTION, true);
$options = [
    PDO::ATTR_CURSOR => PDO::CURSOR_FWDONLY,
    PDO::SQLSRV_ATTR_CURSOR_SCROLL_TYPE => PDO::SQLSRV_CURSOR_STATIC,
];

foreach ([false, true] as $emulate) {
    $conn->setAttribute(PDO::ATTR_EMULATE_PREPARES, $emulate);

    foreach ([$options, array_reverse($options, true)] as $cursorOptions) {
        try {
            $conn->prepare('SELECT 1', $cursorOptions);
            throw new RuntimeException('Expected incompatible cursor options to be rejected');
        } catch (PDOException $e) {
            if ($e->getCode() !== 'IMSSP' || ($e->errorInfo[1] ?? null) !== -69) {
                throw $e;
            }
            echo "Invalid cursor pairing rejected\n";
        }
    }
}
?>
--EXPECT--
Invalid cursor pairing rejected
Invalid cursor pairing rejected
Invalid cursor pairing rejected
Invalid cursor pairing rejected
