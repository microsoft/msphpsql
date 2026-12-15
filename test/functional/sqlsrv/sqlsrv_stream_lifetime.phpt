--TEST--
Field stream aliases, implicit cleanup and forced invalidation preserve statement lifetime
--SKIPIF--
<?php require('skipif.inc'); ?>
--FILE--
<?php
require_once('MsCommon.inc');

function fieldStream($stmt)
{
    if (!sqlsrv_fetch($stmt)) {
        fatalError('Fetch failed.');
    }
    $stream = sqlsrv_get_field($stmt, 0, SQLSRV_PHPTYPE_STREAM(SQLSRV_ENC_BINARY));
    if (!is_resource($stream)) {
        fatalError('Expected a binary stream.');
    }
    return $stream;
}

function checkLifetime($condition, $message)
{
    if (!$condition) {
        fatalError($message);
    }
}

$conn = connect();
$before = count(get_resources('SQL Server Statement'));
foreach (array(array(), array('Scrollable' => SQLSRV_CURSOR_CLIENT_BUFFERED)) as $options) {
    $stmt = sqlsrv_query($conn, "SELECT CONVERT(varbinary(max), 'hello')", array(), $options);
    $stream = fieldStream($stmt);
    $alias = $stream;
    $stmtAlias = $stmt;
    unset($stmt, $stmtAlias, $stream);
    checkLifetime(fread($alias, 5) === 'hello', 'Stream alias lost its statement.');
    unset($alias);
    checkLifetime(count(get_resources('SQL Server Statement')) === $before, 'Alias retained the statement.');
}
echo "Aliases: passed\n";

$stmt = sqlsrv_prepare($conn, "SELECT CONVERT(varbinary(max), 'hello'); SELECT 2");
checkLifetime(sqlsrv_execute($stmt), 'Execute failed.');
$stream = fieldStream($stmt);
unset($stream);
checkLifetime(sqlsrv_next_result($stmt) === true && sqlsrv_fetch($stmt), 'Statement lost after stream cleanup.');
checkLifetime(sqlsrv_get_field($stmt, 0) === 2, 'Unexpected next result.');
checkLifetime(sqlsrv_execute($stmt), 'Re-execute failed.');
$stream = fieldStream($stmt);
$alias = $stream;
checkLifetime(sqlsrv_next_result($stmt) === true, 'Next result failed.');
checkLifetime(!is_resource($stream) && !is_resource($alias), 'Next result left a live stream.');
unset($stream, $alias);
checkLifetime(sqlsrv_execute($stmt), 'Execute after forced close failed.');
$stream = fieldStream($stmt);
checkLifetime(sqlsrv_execute($stmt), 'Execute with an active stream failed.');
checkLifetime(!is_resource($stream), 'Re-execute left a live stream.');
unset($stream);
$stream = fieldStream($stmt);
checkLifetime(sqlsrv_free_stmt($stmt), 'Free statement failed.');
checkLifetime(!is_resource($stream), 'Free statement left a live stream.');
unset($stream);
echo "Statement reuse and close: passed\n";

$stmt = sqlsrv_query($conn, "SELECT CONVERT(varbinary(max), 'first'), CONVERT(varbinary(max), 'second') UNION ALL SELECT 0x41, 0x42");
$stream = fieldStream($stmt);
$next = sqlsrv_get_field($stmt, 1, SQLSRV_PHPTYPE_STREAM(SQLSRV_ENC_BINARY));
checkLifetime(!is_resource($stream) && stream_get_contents($next) === 'second', 'Next field did not invalidate the old stream.');
unset($stream);
checkLifetime(sqlsrv_fetch($stmt), 'Next row failed.');
checkLifetime(!is_resource($next), 'Next row left a live stream.');
unset($next);
sqlsrv_free_stmt($stmt);
echo "Field and row advancement: passed\n";

$stmt = sqlsrv_prepare($conn, "SELECT CONVERT(varbinary(max), 'hello')");
checkLifetime(sqlsrv_execute($stmt), 'Execute before cancel failed.');
$stream = fieldStream($stmt);
checkLifetime(sqlsrv_cancel($stmt), 'Cancel failed.');
checkLifetime(!is_resource($stream), 'Cancel left a live stream.');
unset($stream);
checkLifetime(sqlsrv_execute($stmt), 'Execute after cancel failed.');
$stream = fieldStream($stmt);
$cycle = new stdClass();
$cycle->self = $cycle;
$cycle->stmt = $stmt;
$cycle->stream = $stream;
unset($cycle, $stmt, $stream);
gc_collect_cycles();
checkLifetime(count(get_resources('SQL Server Statement')) === $before, 'A PHP object cycle retained the statement.');

try {
    (function () use ($conn) {
        $stmt = sqlsrv_query($conn, "SELECT CONVERT(varbinary(max), 'hello')");
        $stream = fieldStream($stmt);
        throw new RuntimeException('unwind');
    })();
} catch (RuntimeException $e) {
    checkLifetime($e->getMessage() === 'unwind', 'Unexpected exception.');
}
checkLifetime(count(get_resources('SQL Server Statement')) === $before, 'Exception unwinding retained the statement.');
echo "Cancel, GC and exception cleanup: passed\n";

$stmt = sqlsrv_query($conn, "SELECT CONVERT(varbinary(max), 'hello')");
$stream = fieldStream($stmt);
$alias = $stream;
unset($stmt);
checkLifetime(fclose($stream), 'Explicit stream close failed.');
checkLifetime(!is_resource($alias), 'Explicit close left an alias live.');
unset($stream, $alias);
checkLifetime(count(get_resources('SQL Server Statement')) === $before, 'Explicit close retained a statement.');

$stmt = sqlsrv_query($conn, "SELECT CONVERT(varbinary(max), 'hello')");
$stream = fieldStream($stmt);
unset($stmt);
checkLifetime(sqlsrv_close($conn), 'Connection close failed.');
checkLifetime(!is_resource($stream), 'Connection close left a live stream.');
unset($stream);
echo "Stream and connection close: passed\n";
?>
--EXPECT--
Aliases: passed
Statement reuse and close: passed
Field and row advancement: passed
Cancel, GC and exception cleanup: passed
Stream and connection close: passed
