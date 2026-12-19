--TEST--
A destructor of a replaced output value may free the statement while outputs are delivered
--SKIPIF--
<?php require('skipif.inc'); ?>
--FILE--
<?php
require_once('MsCommon.inc');

class FreesStatement {
    public function __destruct() {
        global $stmt;
        if ($stmt) {
            sqlsrv_free_stmt($stmt);
            $stmt = null;
        }
        $GLOBALS['destroyed']++;
    }
}

$destroyed = 0;
$conn = connect();
$proc = 'srv_1704_reentrant_dispose';
dropProc($conn, $proc);
if (!sqlsrv_query($conn, "CREATE PROCEDURE $proc @s nvarchar(16) OUTPUT, @i int OUTPUT
    AS BEGIN SET NOCOUNT ON; SELECT 1 AS marker; SET @s = N'delivered'; SET @i = @i + 1; END")) {
    die(print_r(sqlsrv_errors(), true));
}

foreach ([1] as $unused) {
    $text = 'old';
    $integer = 1;
    $stmt = sqlsrv_prepare($conn, "{CALL $proc(?, ?)}", [
        [&$text, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR(16)],
        [&$integer, SQLSRV_PARAM_INOUT, SQLSRV_PHPTYPE_INT, SQLSRV_SQLTYPE_INT],
    ]);
    if (!sqlsrv_execute($stmt)) {
        die(print_r(sqlsrv_errors(), true));
    }
    $text = new FreesStatement();
    while (($next = sqlsrv_next_result($stmt)) === true) {
    }
    var_dump($destroyed >= 1, $stmt === null);
    $stmt = null;
    $destroyed = 0;
}

var_dump(sqlsrv_query($conn, 'SELECT 1') !== false);
dropProc($conn, $proc);
sqlsrv_close($conn);
echo "Done\n";
?>
--EXPECT--
bool(true)
bool(true)
bool(true)
Done
