#!/usr/bin/env python3
"""Exercise retry_failed_tests.py with a fake run-tests.php command."""

import contextlib
import io
import os
from pathlib import Path
import sys
import tempfile
import unittest

sys.path.insert(0, str(Path(__file__).resolve().parent))
import retry_failed_tests  # noqa: E402

# Fake runner: like run-tests.php, deletes each .diff before running and reports PASS, SKIP or FAIL.
# A test's .phpt content is the run number it passes on, or "skip" to always report SKIP.
FAKE_RUN_TESTS = r"""
import pathlib, sys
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
    runs = int(content or 0) - 1
    phpt.write_text(str(runs))
    if runs <= 0:
        print(f"PASS Fake test [{test}]")
    else:
        print(f"FAIL Fake test [{test}]")
        phpt.with_suffix(".diff").write_text("new diff")
"""


class RetryFailedTestsTests(unittest.TestCase):
    def run_retry(self, passes_on, **options):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            (root / "fake_run_tests.py").write_text(FAKE_RUN_TESTS, encoding="utf-8")
            for name, attempt in passes_on.items():
                (root / f"{name}.phpt").write_text(str(attempt))
                (root / f"{name}.diff").write_text("diff")
            (root / "ok.phpt").write_text("0")
            args = [f"--{key.replace('_', '-')}={value}" for key, value in options.items()]
            output = io.StringIO()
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
        self.assertIn("Still failing after 2 retries: broken.phpt", output)
        self.assertNotIn("passed on retry: broken", output)

    def test_skip_on_retry_keeps_original_failure(self):
        code, output, calls, remaining = self.run_retry({"skips": "skip", "flaky": 1})
        self.assertEqual(code, 0)
        self.assertEqual(len(calls), 2)
        self.assertEqual(remaining, ["skips"])
        self.assertNotIn("passed on retry: skips", output)
        self.assertIn("Flaky test passed on retry: flaky.phpt", output)

    def test_no_retry_without_failures_or_with_too_many(self):
        code, output, calls, _ = self.run_retry({})
        self.assertEqual((code, calls), (0, []))
        code, output, calls, remaining = self.run_retry({"a": 1, "b": 1, "c": 1}, max_failures=2)
        self.assertEqual((code, calls), (0, []))
        self.assertEqual(remaining, ["a", "b", "c"])
        self.assertIn("not retrying", output)


if __name__ == "__main__":
    unittest.main()
