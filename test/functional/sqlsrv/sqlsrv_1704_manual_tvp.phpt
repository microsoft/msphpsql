--TEST--
Manual TVP sending completes and preserves results, errors and connection reuse
--ENV--
PHPT_EXEC=true
--SKIPIF--
<?php require('skipif.inc'); ?>
--FILE--
<?php
require_once('MsCommon.inc');

function check1704($condition)
{
    if (!$condition) {
        throw new RuntimeException(print_r(sqlsrv_errors(), true) ?: 'Unexpected result');
    }
}

function send1704($stmt)
{
    for ($i = 0; $i < 100; ++$i) {
        $more = sqlsrv_send_stream_data($stmt);
        if ($more !== true) {
            return $more;
        }
    }
    sqlsrv_cancel($stmt);
    throw new RuntimeException('Manual sending did not terminate');
}

function query1704($conn, $sql)
{
    $stmt = sqlsrv_query($conn, $sql);
    check1704($stmt !== false);
    sqlsrv_free_stmt($stmt);
}

$conn = connect();
$ids = 'srv_1704_ids';
$mixed = 'srv_1704_mixed';
$proc = 'srv_1704_count';
dropProc($conn, $proc);
query1704($conn, dropTableTypeSQL($conn, $ids));
query1704($conn, dropTableTypeSQL($conn, $mixed));
query1704($conn, "CREATE TYPE $ids AS TABLE(id int)");
query1704($conn, "CREATE TYPE $mixed AS TABLE(id int, label nvarchar(50))");
query1704($conn, "CREATE PROCEDURE $proc @L $ids READONLY AS
    SET NOCOUNT ON;
    IF EXISTS (SELECT * FROM @L WHERE id < 0) THROW 50001, 'Manual TVP failure', 1;
    SELECT COUNT(*) AS n FROM @L");

foreach ([true, false] as $atExec) {
    foreach ([false, true] as $prepared) {
        foreach ([
            ["{CALL $proc(?)}", $ids, [[1], [2]]],
            ['SELECT COUNT(*) AS n FROM ?', $ids, [[1], [2]]],
            ['SELECT COUNT(*) AS n FROM ?', $ids, [[3]]],
            ['SELECT COUNT(*) AS n FROM ?', $mixed, [[1, 'one'], [2, null]]],
        ] as [$sql, $type, $rows]) {
            $tvp = [$type => $rows];
            $params = [[&$tvp, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_TABLE, SQLSRV_SQLTYPE_TABLE]];
            $options = ['SendStreamParamsAtExec' => $atExec];
            $stmt = $prepared ? sqlsrv_prepare($conn, $sql, $params, $options)
                              : sqlsrv_query($conn, $sql, $params, $options);
            check1704($stmt !== false);
            for ($run = 0; $run < ($prepared ? 2 : 1); ++$run) {
                if ($prepared) {
                    check1704(sqlsrv_execute($stmt));
                }
                check1704(send1704($stmt) === null);
                check1704(send1704($stmt) === null);
                $row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC);
                check1704($row !== false && $row !== null && $row['n'] === count($rows));
                check1704(sqlsrv_next_result($stmt) === null);
            }
            sqlsrv_free_stmt($stmt);
            query1704($conn, 'SELECT 1');
        }
    }
}
echo "TVP completion and reuse passed\n";

$tvp = [$ids => [[-1]]];
$stmt = sqlsrv_prepare($conn, "{CALL $proc(?)}",
    [[&$tvp, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_TABLE, SQLSRV_SQLTYPE_TABLE]],
    ['SendStreamParamsAtExec' => false]);
check1704($stmt !== false && sqlsrv_execute($stmt));
check1704(send1704($stmt) === false);
$errors = sqlsrv_errors(SQLSRV_ERR_ERRORS);
check1704($errors !== null && in_array(50001, array_column($errors, 'code'), true));
check1704(send1704($stmt) === false);
check1704(sqlsrv_errors(SQLSRV_ERR_ERRORS) !== null);
query1704($conn, 'SELECT 1');
$tvp = [$ids => [[1], [2]]];
check1704(sqlsrv_execute($stmt));
check1704(send1704($stmt) === null);
check1704(sqlsrv_fetch_array($stmt, SQLSRV_FETCH_NUMERIC) === [2]);
sqlsrv_free_stmt($stmt);
echo "Error recovery passed\n";

$stmt = sqlsrv_prepare($conn, "{CALL $proc(?)}",
    [[&$tvp, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_TABLE, SQLSRV_SQLTYPE_TABLE]],
    ['SendStreamParamsAtExec' => false]);
check1704($stmt !== false && sqlsrv_execute($stmt));
check1704(sqlsrv_send_stream_data($stmt) === true);
check1704(sqlsrv_cancel($stmt));
sqlsrv_free_stmt($stmt);
$stmt = sqlsrv_query($conn, 'SELECT COUNT(*) FROM ?',
    [[[$ids => [[1], [2]]], SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_TABLE, SQLSRV_SQLTYPE_TABLE]]);
check1704($stmt !== false && sqlsrv_fetch_array($stmt, SQLSRV_FETCH_NUMERIC) === [2]);
sqlsrv_free_stmt($stmt);
echo "Cancellation recovery passed\n";

dropProc($conn, $proc);
query1704($conn, dropTableTypeSQL($conn, $mixed));
query1704($conn, dropTableTypeSQL($conn, $ids));
sqlsrv_close($conn);
?>
--EXPECT--
TVP completion and reuse passed
Error recovery passed
Cancellation recovery passed
