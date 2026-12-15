#!/usr/bin/env python3
"""Verify that the streaming CI gate cannot turn missing or skipped coverage green."""

import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest


GATE = Path(__file__).with_name("run_streaming_regressions.php")
RUNNER = r"""<?php
if (getenv('REPORT_EXIT_STATUS') !== '1' || getenv('NO_INTERACTION') !== '1') {
    exit(19);
}
$report = $argv[array_search('-W', $argv, true) + 1];
$tests = array_values(array_filter($argv, fn($arg) => str_ends_with($arg, '.phpt')));
$scenario = getenv('STREAM_GATE_SCENARIO');
if ($scenario === 'empty') {
    exit(0);
}
$lines = [];
foreach ($tests as $test) {
    $result = in_array($scenario, ['SKIPPED', 'FAILED', 'BORKED', 'WARNED'], true) ? $scenario : 'PASSED';
    $lines[] = "$result\t$test";
}
if ($scenario === 'partial') {
    array_pop($lines);
}
if ($scenario === 'duplicate') {
    $lines[1] = $lines[0];
}
if ($scenario === 'unexpected') {
    $lines[0] = "PASSED\t" . __FILE__;
}
file_put_contents($report, implode("\n", $lines) . "\n");
exit($scenario === 'nonzero' ? 7 : 0);
"""


class StreamingRegressionGateTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.php = os.environ.get("TEST_PHP_EXECUTABLE") or shutil.which("php")
        if not cls.php:
            raise RuntimeError("PHP is required to exercise the streaming regression gate")

    def run_gate(self, root, suite="sqlsrv", scenario="passed"):
        directory = root / suite
        directory.mkdir(exist_ok=True)
        names = {
            "sqlsrv": [
                "sqlsrv_1704_manual_tvp.phpt",
                "sqlsrv_1704_stream_parameters.phpt",
                "sqlsrv_1704_cancel_reexecute.phpt",
            ],
            "pdo_sqlsrv": ["pdo_1704_tvp_streams.phpt"],
        }
        for name in names[suite]:
            (directory / name).touch()
        runner = root / "run-tests.php"
        runner.write_text(RUNNER, encoding="utf-8")
        env = dict(os.environ, STREAM_GATE_SCENARIO=scenario, REPORT_EXIT_STATUS="0")
        return subprocess.run(
            [self.php, "-n", str(GATE), str(runner), str(directory)],
            env=env, text=True, capture_output=True, timeout=20,
        )

    def test_complete_pass_is_required_for_both_suites(self):
        for suite in ("sqlsrv", "pdo_sqlsrv"):
            with self.subTest(suite=suite), tempfile.TemporaryDirectory() as temp:
                result = self.run_gate(Path(temp), suite=suite)
                self.assertEqual(result.returncode, 0, result.stdout + result.stderr)

    def test_incomplete_or_unsuccessful_results_fail_even_with_zero_runner_exit(self):
        for scenario in ("empty", "partial", "duplicate", "unexpected", "SKIPPED", "FAILED", "BORKED", "WARNED", "nonzero"):
            with self.subTest(scenario=scenario), tempfile.TemporaryDirectory() as temp:
                result = self.run_gate(Path(temp), scenario=scenario)
                self.assertNotEqual(result.returncode, 0, result.stdout + result.stderr)

    def test_missing_regression_or_runner_fails(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            self.run_gate(root)
            for path in (root / "sqlsrv" / "sqlsrv_1704_manual_tvp.phpt", root / "run-tests.php"):
                path.unlink()
                result = subprocess.run(
                    [self.php, "-n", str(GATE), str(root / "run-tests.php"), str(root / "sqlsrv")],
                    text=True, capture_output=True, timeout=20,
                )
                self.assertNotEqual(result.returncode, 0, result.stdout + result.stderr)
                path.touch()


if __name__ == "__main__":
    unittest.main()
