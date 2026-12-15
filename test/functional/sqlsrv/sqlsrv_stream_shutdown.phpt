--TEST--
Field stream shutdown exits cleanly with live, aliased and closed resources
--DESCRIPTION--
Check child process exit status as well as output, so a crash after the last
echo during PHP resource shutdown cannot be mistaken for a successful test.
--SKIPIF--
<?php
require('skipif.inc');
if (!function_exists('proc_open')) {
    die('skip proc_open is required to check shutdown exit status');
}
?>
--FILE--
<?php
require_once('MsCommon.inc');

if ($argc > 1) {
    $mode = $argv[1];
    $conn = connect();
    $options = $mode === 'buffered' ? array('Scrollable' => SQLSRV_CURSOR_CLIENT_BUFFERED) : array();
    $stmt = sqlsrv_query($conn, "SELECT REPLICATE(CAST('x' AS varchar(max)), 200000)", array(), $options);
    if ($stmt === false || !sqlsrv_fetch($stmt)) {
        fatalError('Could not fetch shutdown stream.');
    }
    $stream = sqlsrv_get_field($stmt, 0);
    if (!is_resource($stream) || fread($stream, 1) !== 'x') {
        fatalError('Could not read shutdown stream.');
    }
    $alias = $stream;
    if ($mode === 'stream-only') {
        unset($stmt);
    } elseif ($mode === 'closed-connection') {
        if (!sqlsrv_close($conn) || is_resource($stream) || is_resource($alias)) {
            fatalError('Connection close did not invalidate shutdown streams.');
        }
    } elseif ($mode === 'cycle') {
        $cycle = new stdClass();
        $cycle->self = $cycle;
        $cycle->stmt = $stmt;
        $cycle->stream = $stream;
        unset($cycle, $stmt, $stream, $alias);
    }
    echo "Ready for shutdown\n";
    exit(0);
}

foreach (array('live', 'stream-only', 'closed-connection', 'buffered', 'cycle') as $mode) {
    $command = escapeshellarg(PHP_BINARY) . ' ' . getenv('TEST_PHP_EXTRA_ARGS')
        . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($mode);
    $process = proc_open($command, array(
        0 => array('pipe', 'r'),
        1 => array('pipe', 'w'),
        2 => array('redirect', 1)
    ), $pipes);
    if (!is_resource($process)) {
        fatalError('Could not launch shutdown child.');
    }
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $status = proc_close($process);
    if ($status !== 0 || trim($output) !== 'Ready for shutdown') {
        fatalError("Shutdown failed ($mode, exit $status): $output");
    }
    echo "$mode: passed\n";
}
?>
--EXPECT--
live: passed
stream-only: passed
closed-connection: passed
buffered: passed
cycle: passed
