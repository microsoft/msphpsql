#!/usr/bin/env python3
"""Exercise retry_failed_tests.py with a fake run-tests.php command."""

import contextlib
import io
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
import time
import unittest

sys.path.insert(0, str(Path(__file__).resolve().parent))
import retry_failed_tests  # noqa: E402

OUTPUT_PY = Path(__file__).resolve().parents[1] / "functional" / "output.py"

# Fake runner: like run-tests.php, deletes each .diff before running and reports PASS, SKIP or FAIL.
# A test's .phpt content is the run number it passes on, "skip" to always report SKIP, "warn" to
# report run-tests.php's built-in retry pass, "hang" to block until it is stopped, or "orphan" to
# exit while a child process keeps stdout open.
FAKE_RUN_TESTS = r"""
import pathlib, sys, time
pathlib.Path("calls.txt").open("a").write(" ".join(sys.argv[1:]) + "\n")
for test in sys.argv[1:]:
    phpt = pathlib.Path(test)
    if phpt.suffix != ".phpt":
        continue
    phpt.with_suffix(".diff").unlink(missing_ok=True)
    content = phpt.read_text()
    if content == "skip":
        print(f"SKIP Fake test [{test}] reason: environment")
        continue
    if content == "warn":
        print(f"WARN Fake test [{test}]  (warn: Test passed on retry attempt)")
        continue
    if content == "hang":
        sys.stdout.flush()
        time.sleep(60)
    if content == "orphan":
        import subprocess
        sys.stdout.flush()
        subprocess.Popen([sys.executable, "-c", "import time; time.sleep(60)"])
        sys.exit(0)
    if content == "unicode":
        sys.stdout.buffer.write(b"PASS Fake " + bytes([0x81]) + f" [{test}]\n".encode("ascii"))
        sys.stdout.buffer.flush()
        continue
    runs = int(content or 0) - 1
    phpt.write_text(str(runs))
    if runs <= 0:
        print(f"PASS Fake test [{test}]")
    else:
        print(f"FAIL Fake test [{test}]")
        phpt.with_suffix(".diff").write_text("new diff")
"""


class RetryFailedTestsTests(unittest.TestCase):
    class Cp1252Stream(io.StringIO):
        encoding = "cp1252"

        def write(self, text):
            text.encode(self.encoding)
            return super().write(text)

    def run_retry(self, passes_on, log_text=None, missing_diffs=(), output_stream=None, **options):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            (root / "fake_run_tests.py").write_text(FAKE_RUN_TESTS, encoding="utf-8")
            for name, attempt in passes_on.items():
                (root / f"{name}.phpt").write_text(str(attempt))
                if name not in missing_diffs:
                    (root / f"{name}.diff").write_text("diff")
            (root / "ok.phpt").write_text("0")
            args = [f"--{key.replace('_', '-')}={value}" for key, value in options.items()]
            if log_text is not None:
                (root / "first.log").write_text(log_text, encoding="utf-8")
                args.append("--log=first.log")
            output = output_stream if output_stream is not None else io.StringIO()
            cwd = os.getcwd()
            os.chdir(root)
            try:
                with contextlib.redirect_stdout(output):
                    code = retry_failed_tests.main(args + ["--", sys.executable, "fake_run_tests.py", "--no-color"])
            finally:
                os.chdir(cwd)
            calls = (root / "calls.txt").read_text().splitlines() if (root / "calls.txt").exists() else []
            remaining = sorted(path.stem for path in root.glob("*.diff"))
            return code, output.getvalue(), calls, remaining

    def test_only_failed_tests_rerun_until_they_pass(self):
        code, output, calls, remaining = self.run_retry({"flaky": 1, "slow": 2})
        self.assertEqual(code, 0)
        self.assertEqual(calls, ["--no-color flaky.phpt slow.phpt", "--no-color slow.phpt"])
        self.assertEqual(remaining, [])
        self.assertIn("Flaky test passed on retry: flaky.phpt", output)
        self.assertIn("Flaky test passed on retry: slow.phpt", output)

    def test_persistent_failures_are_left_for_reporting(self):
        code, output, calls, remaining = self.run_retry({"broken": 9, "flaky": 1}, attempts=2)
        self.assertEqual(code, 0)
        self.assertEqual(len(calls), 2)
        self.assertEqual(remaining, ["broken"])
        self.assertIn("Still failing after retries: broken.phpt", output)
        self.assertNotIn("passed on retry: broken", output)

    def test_skip_on_retry_keeps_original_failure(self):
        code, output, calls, remaining = self.run_retry({"skips": "skip", "flaky": 1})
        self.assertEqual(code, 0)
        self.assertEqual(len(calls), 2)
        self.assertEqual(remaining, ["skips"])
        self.assertNotIn("passed on retry: skips", output)
        self.assertIn("Flaky test passed on retry: flaky.phpt", output)

    def test_builtin_retry_warning_counts_as_pass(self):
        code, output, calls, remaining = self.run_retry({"flaky": "warn"})
        self.assertEqual((code, len(calls), remaining), (0, 1, []))
        self.assertIn("Flaky test passed on retry: flaky.phpt", output)

    def test_time_budget_stops_retries_and_keeps_failure(self):
        started = time.monotonic()
        code, output, calls, remaining = self.run_retry({"hangs": "hang"}, time_budget=2)
        self.assertLess(time.monotonic() - started, 30)
        self.assertEqual((code, len(calls), remaining), (0, 1, ["hangs"]))
        self.assertIn("Stopped retries after the 2-second time budget", output)
        self.assertNotIn("passed on retry", output)

    def test_incomplete_first_run_fails_before_retrying(self):
        summary = ("FAIL Fake [flaky.phpt]\nNumber of tests :   10      9\n"
                   "Tests failed    :    1 ( 10.0%) --------\nTime taken      : 5 seconds\n")
        cases = (
            ("FAIL Fake [flaky.phpt]\n", "first test run did not finish"),
            ("FAIL Fake [flaky.phpt]\nTime taken      : 5 seconds\n"
             "Number of tests :   10      9\nTests failed    :    1 ( 10.0%) --------\n",
             "first test run did not finish"),
            ("Number of tests :    4      0\nTests failed    :    0 (  0.0%)\n"
             "Tests skipped   :    4\nTime taken      : 1 seconds\n",
             "every test was skipped"),
            ("Number of tests :   10      9\nTests failed    :    0 (  0.0%)\n"
             "Tests borked    :    1 ( 10.0%) --------\nTime taken      : 5 seconds\n",
             "1 borked test"),
        )
        for log, message in cases:
            with self.subTest(message=message):
                code, output, calls, remaining = self.run_retry({"flaky": 1}, log_text=log)
                self.assertEqual((code, calls, remaining), (1, [], ["flaky"]))
                self.assertIn(message, output)
        code, output, calls, remaining = self.run_retry({"flaky": 1}, log_text=summary)
        self.assertEqual((code, len(calls), remaining), (0, 1, []))

    def test_missing_failure_diff_fails_before_retrying(self):
        summary = ("FAIL Fake [flaky.phpt]\nNumber of tests :   10      9\n"
                   "Tests failed    :    1 ( 10.0%) --------\nTime taken      : 5 seconds\n")
        code, output, calls, remaining = self.run_retry(
            {"flaky": 1}, log_text=summary, missing_diffs=("flaky",)
        )
        self.assertEqual((code, calls, remaining), (1, [], []))
        self.assertIn("reports 1 failed test(s), but only 0 failure .diff file(s) exist", output)

    def test_unencodable_pass_output_is_escaped_without_losing_pass(self):
        output = self.Cp1252Stream()
        code, text, calls, remaining = self.run_retry(
            {"flaky": "unicode"}, output_stream=output
        )
        self.assertEqual((code, len(calls), remaining), (0, 1, []))
        self.assertIn(r"\ufffd", text)

    def test_time_budget_stops_children_that_outlive_the_runner(self):
        started = time.monotonic()
        code, output, calls, remaining = self.run_retry({"orphan": "orphan"}, time_budget=2)
        self.assertLess(time.monotonic() - started, 30)
        self.assertEqual((code, len(calls), remaining), (0, 1, ["orphan"]))
        self.assertIn("Stopped retries after the 2-second time budget", output)

    def test_output_resolves_bare_names_within_the_log_suite(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            shutil.copy(OUTPUT_PY, root / "output.py")
            for suite in ("sqlsrv", "pdo_sqlsrv"):
                (root / suite).mkdir()
                (root / f"{suite}.log").write_text("FAIL Shared test [test_shared.phpt] \n", encoding="utf-8")
            # Only the pdo_sqlsrv copy still fails after retries.
            (root / "pdo_sqlsrv" / "test_shared.diff").write_text("diff", encoding="utf-8")
            subprocess.run([sys.executable, "output.py", "--LOGFILENAME"], cwd=root, check=True, capture_output=True)
            self.assertIn('failures="0"', (root / "sqlsrv.xml").read_text(encoding="utf-8"))
            self.assertIn('failures="1"', (root / "pdo_sqlsrv.xml").read_text(encoding="utf-8"))

    def test_no_retry_without_failures_or_with_too_many(self):
        code, output, calls, _ = self.run_retry({})
        self.assertEqual((code, calls), (0, []))
        code, output, calls, remaining = self.run_retry({"a": 1, "b": 1, "c": 1}, max_failures=2)
        self.assertEqual((code, calls), (0, []))
        self.assertEqual(remaining, ["a", "b", "c"])
        self.assertIn("not retrying", output)


if __name__ == "__main__":
    unittest.main()
