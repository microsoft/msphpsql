--TEST--
GitHub issue 1702 - abandoned field streams release their statements
--SKIPIF--
<?php require('skipif.inc'); ?>
--FILE--
<?php
require_once('MsCommon.inc');

function abandonStream($conn, $type, $size, $prepared, $read, $release)
{
    $sql = "SELECT CONVERT($type, REPLICATE(CAST('x' AS varchar(max)), $size))";
    $stmt = $prepared ? sqlsrv_prepare($conn, $sql) : sqlsrv_query($conn, $sql);
    if ($stmt === false || ($prepared && !sqlsrv_execute($stmt)) || !sqlsrv_fetch($stmt)) {
        fatalError('Could not fetch stream row.');
    }
    $stream = sqlsrv_get_field($stmt, 0);
    if (!is_resource($stream)) {
        fatalError('Expected a field stream.');
    }
    if ($read === 'partial' && fread($stream, 1) !== 'x') {
        fatalError('Partial stream read failed.');
    }
    if ($read === 'full' && stream_get_contents($stream) !== str_repeat('x', $size)) {
        fatalError('Full stream read failed.');
    }
    if ($release === 'stream-first') {
        $stream = null;
        $stmt = null;
    } elseif ($release === 'statement-first') {
        unset($stmt);
        unset($stream);
    }
    // The remaining case drops both references at function exit.
}

foreach (array(false, true) as $mars) {
    $conn = connect(array('MultipleActiveResultSets' => $mars));
    foreach (array('varchar(max)', 'nvarchar(max)', 'varbinary(max)') as $type) {
        foreach (array(20000, 200000) as $size) {
            foreach (array(false, true) as $prepared) {
                foreach (array('unread', 'partial', 'full') as $read) {
                    foreach (array('stream-first', 'statement-first', 'scope') as $release) {
                        $before = count(get_resources('SQL Server Statement'));
                        abandonStream($conn, $type, $size, $prepared, $read, $release);
                        if (count(get_resources('SQL Server Statement')) !== $before) {
                            fatalError("Statement retained: $type, $size, $read, $release.");
                        }
                        gc_collect_cycles();
                        $stmt = sqlsrv_query($conn, 'SELECT 1');
                        if ($stmt === false || !sqlsrv_fetch($stmt) || sqlsrv_get_field($stmt, 0) !== 1) {
                            fatalError('Connection is busy after implicit cleanup.');
                        }
                        sqlsrv_free_stmt($stmt);
                    }
                }
            }
        }
    }
    $stmt = sqlsrv_query($conn, 'CREATE TABLE #stream_cleanup (completed int); INSERT INTO #stream_cleanup VALUES (0)');
    if ($stmt === false) {
        fatalError('Could not create cleanup table.');
    }
    sqlsrv_free_stmt($stmt);
    $stmt = sqlsrv_query($conn, "BEGIN TRANSACTION; SELECT REPLICATE(CAST('x' AS varchar(max)), 200000) FROM #stream_cleanup; UPDATE #stream_cleanup SET completed = 1; COMMIT TRANSACTION");
    if ($stmt === false || !sqlsrv_fetch($stmt)) {
        fatalError('Could not start streaming batch.');
    }
    $stream = sqlsrv_get_field($stmt, 0);
    if (!is_resource($stream)) {
        fatalError('Expected an unread batch stream.');
    }
    unset($stmt, $stream);
    $stmt = sqlsrv_query($conn, 'SET LOCK_TIMEOUT 5000; ALTER TABLE #stream_cleanup ADD extra int; ALTER TABLE #stream_cleanup DROP COLUMN extra; SELECT completed, @@TRANCOUNT FROM #stream_cleanup');
    if ($stmt === false) {
        fatalError('DDL blocked after abandoning the stream.');
    }
    while (sqlsrv_num_fields($stmt) === 0) {
        if (sqlsrv_next_result($stmt) !== true) {
            fatalError('Missing batch completion result.');
        }
    }
    if (!sqlsrv_fetch($stmt) || sqlsrv_get_field($stmt, 0) !== 1 || sqlsrv_get_field($stmt, 1) !== 0) {
        fatalError('Implicit cleanup did not drain and commit the remaining batch.');
    }
    sqlsrv_free_stmt($stmt);
    sqlsrv_close($conn);
    echo $mars ? "MARS on: passed\n" : "MARS off: passed\n";
}
?>
--EXPECT--
MARS off: passed
MARS on: passed
