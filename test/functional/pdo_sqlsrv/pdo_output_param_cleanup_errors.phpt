--TEST--
PDO destructor finalization preserves exceptions and survives released output bindings
--SKIPIF--
<?php require('skipif.inc'); ?>
--FILE--
<?php
require_once('MsCommon.inc');

$conn = connect();
$proc = getTempProcName('output_cleanup_errors');
$conn->exec("CREATE PROCEDURE $proc @s nvarchar(50) OUTPUT, @good nvarchar(50) OUTPUT AS
    SET NOCOUNT ON;
    SELECT 1 AS a; SELECT 2 AS b;
    SET @s = N'Too long'; SET @good = N'Final';");

foreach (['close', 'destroy', 'unwind'] as $mode) {
    $out = $good = '';
    $stmt = $conn->prepare("{CALL $proc(?, ?)}");
    $stmt->bindParam(1, $out, PDO::PARAM_STR, 3, PDO::SQLSRV_ENCODING_UTF8);
    $stmt->bindParam(2, $good, PDO::PARAM_STR, 50, PDO::SQLSRV_ENCODING_UTF8);
    $stmt->execute();
    if ($mode === 'close') {
        try {
            $stmt->closeCursor();
            throw new Exception('Explicit close did not report truncation');
        } catch (PDOException $e) {
            if ($e->getCode() !== 'IMSSP') {
                throw $e;
            }
        }
        $stmt = null;
        if ($good !== 'Final') {
            throw new Exception('A conversion failure prevented another output from finalizing');
        }
    } elseif ($mode === 'destroy') {
        $stmt = null;
        if ($good !== 'Final') {
            throw new Exception('A bad output prevented another output from finalizing');
        }
    } else {
        try {
            try {
                throw new RuntimeException('original');
            } finally {
                $stmt = null;
            }
        } catch (RuntimeException $e) {
            if ($e->getMessage() !== 'original' || $good !== 'Final') {
                throw new Exception('Destructor changed the active exception or skipped cleanup');
            }
        }
    }
    echo "$mode: PASS\n";
}

$out = $good = '';
$replacement = 'Unexecuted';
$stmt = $conn->prepare("{CALL $proc(?, ?)}");
$stmt->bindParam(1, $out, PDO::PARAM_STR, 50, PDO::SQLSRV_ENCODING_UTF8);
$stmt->bindParam(2, $good, PDO::PARAM_STR, 50, PDO::SQLSRV_ENCODING_UTF8);
$stmt->execute();
$before = $out;
$stmt->bindParam(1, $replacement, PDO::PARAM_STR, 50, PDO::SQLSRV_ENCODING_UTF8);
unset($good);
$stmt = null;
if ($out !== $before || $replacement !== 'Unexecuted') {
    throw new Exception('Rebinding wrote a late result into a replaced output target');
}
echo "rebind: PASS\n";

$out = $good = $replacement = '';
$stmt = $conn->prepare("EXEC $proc @s = :s, @good = :good");
$stmt->bindParam(':s', $out, PDO::PARAM_STR, 50, PDO::SQLSRV_ENCODING_UTF8);
$stmt->bindParam(':good', $good, PDO::PARAM_STR, 50, PDO::SQLSRV_ENCODING_UTF8);
$stmt->execute();
$stmt->bindParam(':s', $replacement, PDO::PARAM_STR, 50, PDO::SQLSRV_ENCODING_UTF8);
$stmt->execute();
$stmt->closeCursor();
$stmt = null;
if ($replacement !== 'Too long' || $good !== 'Final') {
    throw new Exception('Re-execution did not replace the retained output reference');
}
echo "reexecute: PASS\n";

$failedProc = $proc . '_fail';
$conn->exec("CREATE PROCEDURE $failedProc @s nvarchar(50) OUTPUT, @fail bit AS
    SET NOCOUNT ON; SELECT 1 AS a;
    IF @fail = 1 THROW 50000, 'Drain failed', 1;
    SET @s = N'Final';");
foreach (['drain', 'completion', 'reexecute'] as $mode) {
    $out = '';
    $fail = 1;
    $stmt = $conn->prepare("{CALL $failedProc(?, ?)}");
    $stmt->bindParam(1, $out, PDO::PARAM_STR, 50, PDO::SQLSRV_ENCODING_UTF8);
    $stmt->bindParam(2, $fail, PDO::PARAM_INT);
    $stmt->execute();
    if ($mode !== 'drain') {
        try {
            $stmt->closeCursor();
            throw new Exception('Explicit completion did not report the traversal error');
        } catch (PDOException $e) {
            if (strpos($e->getMessage(), 'Drain failed') === false) {
                throw $e;
            }
        }
        $out = 'Changed after failure';
    }
    if ($mode === 'reexecute') {
        $fail = 0;
        $stmt->execute();
    }
    $expected = $mode === 'reexecute' ? 'Final' : $out;
    $stmt = null;
    if ($out !== $expected) {
        throw new Exception("Failed $mode finalized an incomplete output");
    }
    echo $mode === 'reexecute' ? "reexecute after failure: PASS\n" : "failed $mode: PASS\n";
}
$conn = null;

$conn = connect();
$conn->setAttribute(PDO::SQLSRV_ATTR_BATCH_ERROR_CONTINUE, true);
$conn->exec('CREATE TABLE #output_continue_effects (n int)');
$proc = getTempProcName('output_continue');
$conn->exec("CREATE PROCEDURE $proc @s nvarchar(50) OUTPUT AS
    SET NOCOUNT ON; SET XACT_ABORT OFF;
    SELECT 1 AS marker;
    RAISERROR('Output traversal failed', 16, 1);
    SET @s = N'Final'; SELECT 2 AS marker;
    INSERT INTO #output_continue_effects VALUES (1);");
$completedBatches = 0;
foreach (['destroy', 'complete', 'close'] as $mode) {
    $out = '';
    $stmt = $conn->prepare("{CALL $proc(?)}");
    $stmt->bindParam(1, $out, PDO::PARAM_STR, 50, PDO::SQLSRV_ENCODING_UTF8);
    $stmt->execute();
    $stmt->nextRowset();
    $errors = $stmt->errorInfo();
    if (strpos($errors[2] ?? '', 'Output traversal failed') === false) {
        throw new Exception('Continuation did not report the traversal error');
    }
    $out = 'Changed after error';
    if ($mode === 'complete') {
        while ($stmt->nextRowset()) {
        }
    } elseif ($mode === 'close') {
        $stmt->closeCursor();
    }
    $stmt = null;
    $expected = $mode === 'destroy' ? 'Changed after error' : 'Final';
    if ($out !== $expected) {
        throw new Exception("Incorrect output after continuation $mode");
    }
    if ((int)$conn->query('SELECT COUNT(*) FROM #output_continue_effects')->fetchColumn() !== ++$completedBatches) {
        throw new Exception('Cleanup did not finish the pending batch');
    }
    echo "continue $mode: PASS\n";
}
$conn = null;
?>
--EXPECT--
close: PASS
destroy: PASS
unwind: PASS
rebind: PASS
reexecute: PASS
failed drain: PASS
failed completion: PASS
reexecute after failure: PASS
continue destroy: PASS
continue complete: PASS
continue close: PASS
