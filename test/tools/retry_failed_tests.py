#!/usr/bin/env python3
"""Rerun PHPT tests that left .diff files, so transient failures do not fail CI.

Usage: retry_failed_tests.py [--attempts N] [--max-failures N] [--dir DIR] -- RUN_TESTS_COMMAND...

run-tests.php removes a test's .diff file when it passes, and test/functional/output.py
reports a FAIL line whose .diff is gone as passed. This script always exits 0 when it
runs successfully; the remaining .diff files and published results decide the outcome.
"""

import argparse
from pathlib import Path
import subprocess
import sys


def failed_tests(directory):
    return sorted(
        path.with_suffix(".phpt").as_posix()
        for path in Path(directory).glob("*.diff")
        if path.with_suffix(".phpt").is_file()
    )


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--attempts", type=int, default=2, help="maximum reruns of failing tests")
    parser.add_argument("--max-failures", type=int, default=25,
                        help="skip retries when more tests fail, since that is unlikely to be flakiness")
    parser.add_argument("--dir", default=".", help="directory containing the .phpt and .diff files")
    parser.add_argument("command", nargs=argparse.REMAINDER, help="run-tests.php command, after --")
    args = parser.parse_args(argv)
    command = args.command[1:] if args.command[:1] == ["--"] else args.command
    if not command:
        parser.error("a run-tests.php command is required after --")

    initial = failed_tests(args.dir)
    if not initial:
        print("No failed tests to retry.")
        return 0
    if len(initial) > args.max_failures:
        print(f"{len(initial)} tests failed; not retrying more than {args.max_failures}.")
        return 0

    remaining = initial
    for attempt in range(1, args.attempts + 1):
        print(f"Retry {attempt}/{args.attempts}: rerunning {len(remaining)} failed test(s): {' '.join(remaining)}",
              flush=True)
        # Relative test paths resolve from the current directory, like the original run.
        subprocess.run(command + remaining, check=False)
        remaining = failed_tests(args.dir)
        if not remaining:
            break

    for test in sorted(set(initial) - set(remaining)):
        print(f"##vso[task.logissue type=warning]Flaky test passed on retry: {test}")
    if remaining:
        print(f"Still failing after {args.attempts} retries: {' '.join(remaining)}")
    else:
        print("All failed tests passed on retry.")
    return 0


if __name__ == "__main__":
    sys.exit(main())
