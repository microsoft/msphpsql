#!/usr/bin/env python3
"""Rerun PHPT tests that left .diff files, so transient failures do not fail CI.

Usage: retry_failed_tests.py [--attempts N] [--max-failures N] [--time-budget SECONDS] [--dir DIR]
           -- RUN_TESTS_COMMAND...

run-tests.php removes a test's .diff file before running it, and test/functional/output.py
reports a FAIL line whose .diff is gone as passed. A test only counts as fixed when the rerun
prints PASS for it (or run-tests.php's own "passed on retry attempt" warning); otherwise its
original .diff is restored. Retries stop when the time budget runs out. With --log, the script
exits 1 before retrying if the first run's log lacks a complete summary. Otherwise it exits 0;
the remaining .diff files and published results decide the outcome.
"""

import argparse
import os
from pathlib import Path
import re
import signal
import subprocess
import sys
import threading
import time

PASS_LINE = re.compile(r"^PASS .*\[(?P<test>[^\]]+\.phpt)\]")
# run-tests.php reports a --FLAKY-- test that passed on its built-in retry as this warning.
RETRY_PASS_LINE = re.compile(r"^WARN .*\[(?P<test>[^\]]+\.phpt)\].*\(warn: Test passed on retry attempt\)")


def failed_tests(directory):
    return sorted(
        path.with_suffix(".phpt").as_posix()
        for path in Path(directory).glob("*.diff")
        if path.with_suffix(".phpt").is_file()
    )


def normalize(test):
    return os.path.normcase(os.path.normpath(test))


def stop(process):
    """Stop run-tests.php and the PHP processes it started."""
    if os.name == "nt":
        if process.poll() is None:
            subprocess.run(["taskkill", "/F", "/T", "/PID", str(process.pid)], capture_output=True, check=False)
        return
    # Signal the group even if run-tests.php already exited: a child can still hold stdout open.
    # The group ID cannot be reused while any member is alive.
    try:
        os.killpg(process.pid, signal.SIGKILL)
    except (ProcessLookupError, PermissionError):
        pass


def completed_test_count(log):
    """Return the test count from a complete run-tests.php summary in the log, or None."""
    data = Path(log).read_bytes()
    if data.startswith(b"\xff\xfe"):
        text = data.decode("utf-16-le", errors="replace")
    else:
        text = data.decode("utf-8-sig", errors="replace")
    counts = re.findall(r"^Number of tests\s*:\s*(\d+)", text, re.M)
    return int(counts[-1]) if counts and "Time taken" in text else None


def rerun(command, tests, timeout):
    """Run the tests, stream the output and return (tests reported as passed, timed out)."""
    process = subprocess.Popen(command + tests, stdout=subprocess.PIPE, stderr=subprocess.STDOUT,
                               text=True, errors="replace", start_new_session=os.name != "nt")
    expired = threading.Event()

    def on_timeout():
        expired.set()
        stop(process)

    timer = threading.Timer(timeout, on_timeout)
    timer.start()
    reported = set()
    try:
        for line in process.stdout:
            print(line, end="", flush=True)
            match = PASS_LINE.match(line) or RETRY_PASS_LINE.match(line)
            if match:
                reported.add(normalize(match.group("test")))
        process.wait()
    finally:
        timer.cancel()
        process.stdout.close()
    passed = {test for test in tests
              if any(path == normalize(test) or path.endswith(os.sep + normalize(test)) for path in reported)}
    return passed, expired.is_set()


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--attempts", type=int, default=2, help="maximum reruns of failing tests")
    parser.add_argument("--max-failures", type=int, default=25,
                        help="skip retries when more tests fail, since that is unlikely to be flakiness")
    parser.add_argument("--time-budget", type=float, default=900,
                        help="total seconds for all retries; unfinished tests keep their original failure")
    parser.add_argument("--dir", default=".", help="directory containing the .phpt and .diff files")
    parser.add_argument("--log", help="first-run log; fail before retrying unless it has a complete summary")
    parser.add_argument("command", nargs=argparse.REMAINDER, help="run-tests.php command, after --")
    args = parser.parse_args(argv)
    command = args.command[1:] if args.command[:1] == ["--"] else args.command
    if not command:
        parser.error("a run-tests.php command is required after --")

    if args.log:
        # A crashed first run can leave a partial log; retrying would hide the tests it never ran.
        count = completed_test_count(args.log) if Path(args.log).is_file() else None
        if not count:
            print(f"##[error]{args.log} has no complete run-tests.php summary with a nonzero test count; "
                  "the first test run did not finish.")
            return 1

    initial = failed_tests(args.dir)
    if not initial:
        print("No failed tests to retry.")
        return 0
    if len(initial) > args.max_failures:
        print(f"{len(initial)} tests failed; not retrying more than {args.max_failures}.")
        return 0

    deadline = time.monotonic() + args.time_budget
    remaining = initial
    for attempt in range(1, args.attempts + 1):
        budget = deadline - time.monotonic()
        if budget <= 0:
            print(f"Retry time budget of {args.time_budget:g} seconds is used up.")
            break
        print(f"Retry {attempt}/{args.attempts}: rerunning {len(remaining)} failed test(s): {' '.join(remaining)}",
              flush=True)
        diffs = {test: Path(test).with_suffix(".diff").read_bytes() for test in remaining}
        # Relative test paths resolve from the current directory, like the original run.
        passed, timed_out = rerun(command, remaining, budget)
        # run-tests.php deletes a .diff before running, so a SKIP, BORK or stopped run would hide the failure.
        for test, diff in diffs.items():
            diff_path = Path(test).with_suffix(".diff")
            if test not in passed and not diff_path.exists():
                diff_path.write_bytes(diff)
        remaining = [test for test in remaining if test not in passed]
        for test in passed:
            Path(test).with_suffix(".diff").unlink(missing_ok=True)
        if timed_out:
            print(f"##vso[task.logissue type=warning]Stopped retries after the {args.time_budget:g}-second time budget.")
            break
        if not remaining:
            break

    for test in sorted(set(initial) - set(remaining)):
        print(f"##vso[task.logissue type=warning]Flaky test passed on retry: {test}")
    if remaining:
        print(f"Still failing after retries: {' '.join(remaining)}")
    else:
        print("All failed tests passed on retry.")
    return 0


if __name__ == "__main__":
    sys.exit(main())
