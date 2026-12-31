--TEST--
Native json OUTPUT parameters with a streamed input are published only after draining, with SendStreamParamsAtExec on and off
--DESCRIPTION--
A streamed input is sent at execution (SendStreamParamsAtExec true) or by sqlsrv_send_stream_data (false). A zero-row
DML count precedes a rowset, so completion is only known after draining: both the json output and its sibling stay
unchanged until then, a value that fits is then published, and an overflow publishes neither. Without a zero-row
count, every execution of a prepared statement publishes both outputs as soon as the stream is sent.
--SKIPIF--
<?php $jsonRequirement = 'native'; require('skipif_json.inc'); ?>
--FILE--
<?php
require_once('MsCommon.inc');

$conn = connect();
$proc = 'srv_json_out_streamed';
$quiet = 'srv_json_out_streamed_quiet';
dropProc($conn, $proc);
dropProc($conn, $quiet);
// The json value is LEN(@s) + 4 UTF-16 units, so it also shows that the stream arrived.
$sql = "CREATE PROCEDURE $proc @s nvarchar(max), @j json OUTPUT, @k nvarchar(16) OUTPUT AS BEGIN SET NOCOUNT OFF;
    DECLARE @t TABLE (i int); UPDATE @t SET i = 1; SELECT 1 AS r;
    SET @k = N'sib'; SET @j = CONCAT(N'[\"', REPLICATE(N'x', LEN(@s)), N'\"]'); END";
if (!sqlsrv_query($conn, $sql) || !sqlsrv_query($conn, "CREATE PROCEDURE $quiet @s nvarchar(max), @j json OUTPUT,
    @k nvarchar(16) OUTPUT AS BEGIN SET NOCOUNT ON; SET @k = N'sib'; SET @j = CONCAT(N'[', LEN(@s), N']'); END")) {
    die(print_r(sqlsrv_errors(), true));
}

try {
    foreach (array(true, false) as $atExec) {
        foreach (array(24 => 'fit', 23 => 'overflow') as $capacity => $label) {
            $out = 'old';
            $sibling = 'old';
            $stream = fopen('data://text/plain,' . str_repeat('y', 20), 'r');
            $stmt = sqlsrv_query($conn, "{CALL $proc (?, ?, ?)}", array(
                array($stream, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_STREAM(SQLSRV_ENC_CHAR), SQLSRV_SQLTYPE_NVARCHAR('max')),
                array(&$out, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_JSON($capacity)),
                array(&$sibling, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR(16))),
                array('SendStreamParamsAtExec' => $atExec));
            if ($stmt === false) {
                die(print_r(sqlsrv_errors(), true));
            }
            if (!$atExec) {
                while (($sent = sqlsrv_send_stream_data($stmt)) === true) {
                }
                if ($sent === false && sqlsrv_errors() !== null) {
                    die(print_r(sqlsrv_errors(), true));
                }
            }
            // The sibling keeps the NUL padding applied when it was bound, but not the server value.
            $before = var_export($out === 'old' && rtrim($sibling, "\0") === 'old', true);
            do {
                $next = sqlsrv_next_result($stmt);
            } while ($next === true);
            $mode = $atExec ? 'at exec' : 'send_stream_data';
            if ($next === false) {
                $errors = sqlsrv_errors();
                $unchanged = var_export($out === 'old' && rtrim($sibling, "\0") === 'old', true);
                echo "$mode $label: unchanged before drain $before, ", $errors[0]['SQLSTATE'], ' ', $errors[0]['code'], " unchanged $unchanged\n";
            } else {
                echo "$mode $label: unchanged before drain $before, ok ", strlen($out), ' ', substr($out, 0, 3), " $sibling\n";
            }
            sqlsrv_free_stmt($stmt);
            fclose($stream);
        }
    }
    foreach (array(true, false) as $atExec) {
        $stream = null;
        $stmt = sqlsrv_prepare($conn, "{CALL $quiet (?, ?, ?)}", array(
            array(&$stream, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_STREAM(SQLSRV_ENC_CHAR), SQLSRV_SQLTYPE_NVARCHAR('max')),
            array(&$out, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_JSON(10)),
            array(&$sibling, SQLSRV_PARAM_OUT, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR(16))),
            array('SendStreamParamsAtExec' => $atExec));
        for ($i = 1; $i <= 2; $i++) {
            $out = 'old';
            $sibling = 'old';
            $stream = fopen('data://text/plain,' . str_repeat('y', 5 + $i), 'r');
            if (!sqlsrv_execute($stmt)) {
                die(print_r(sqlsrv_errors(), true));
            }
            while (!$atExec && sqlsrv_send_stream_data($stmt)) {
            }
            echo 'prepared ', $atExec ? 'at exec' : 'send_stream_data', " execution $i: $out ", rtrim($sibling, "\0"), "\n";
            fclose($stream);
        }
        sqlsrv_free_stmt($stmt);
    }
    $stmt = sqlsrv_query($conn, 'SELECT 1');
    var_dump($stmt !== false && sqlsrv_fetch($stmt) && (int) sqlsrv_get_field($stmt, 0) === 1);
    sqlsrv_free_stmt($stmt);
} finally {
    dropProc($conn, $proc);
    dropProc($conn, $quiet);
    sqlsrv_close($conn);
}
echo "Done\n";
?>
--EXPECT--
at exec fit: unchanged before drain true, ok 24 ["x sib
at exec overflow: unchanged before drain true, IMSSP -58 unchanged true
send_stream_data fit: unchanged before drain true, ok 24 ["x sib
send_stream_data overflow: unchanged before drain true, IMSSP -58 unchanged true
prepared at exec execution 1: [6] sib
prepared at exec execution 2: [7] sib
prepared send_stream_data execution 1: [6] sib
prepared send_stream_data execution 2: [7] sib
bool(true)
Done
