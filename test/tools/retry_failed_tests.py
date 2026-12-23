#!/usr/bin/env python3
"""Rerun PHPT tests that left .diff files, so transient failures do not fail CI.

Usage: retry_failed_tests.py [--attempts N] [--max-failures N] [--time-budget SECONDS] [--dir DIR]
           -- RUN_TESTS_COMMAND...

run-tests.php removes a test's .diff file before running it, and test/functional/output.py
reports a FAIL line whose .diff is gone as passed. A test only counts as fixed when the rerun
prints PASS for it (or run-tests.php's own "passed on retry attempt" warning); otherwise its
original .diff is restored. Retries stop when the time budget runs out. With --log, the script
exits 1 before retrying if the first run's log lacks a complete summary, executed no tests, or
reports borked tests. Otherwise it exits 0; the remaining .diff files and published results
decide the outcome.
"""

import argparse
import ctypes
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


def create_windows_job():
    from ctypes import wintypes

    class IoCounters(ctypes.Structure):
        _fields_ = [(name, ctypes.c_ulonglong) for name in (
            "ReadOperationCount", "WriteOperationCount", "OtherOperationCount",
            "ReadTransferCount", "WriteTransferCount", "OtherTransferCount",
        )]

    class BasicLimitInformation(ctypes.Structure):
        _fields_ = [
            ("PerProcessUserTimeLimit", ctypes.c_longlong),
            ("PerJobUserTimeLimit", ctypes.c_longlong),
            ("LimitFlags", wintypes.DWORD),
            ("MinimumWorkingSetSize", ctypes.c_size_t),
            ("MaximumWorkingSetSize", ctypes.c_size_t),
            ("ActiveProcessLimit", wintypes.DWORD),
            ("Affinity", ctypes.c_size_t),
            ("PriorityClass", wintypes.DWORD),
            ("SchedulingClass", wintypes.DWORD),
        ]

    class ExtendedLimitInformation(ctypes.Structure):
        _fields_ = [
            ("BasicLimitInformation", BasicLimitInformation),
            ("IoInfo", IoCounters),
            ("ProcessMemoryLimit", ctypes.c_size_t),
            ("JobMemoryLimit", ctypes.c_size_t),
            ("PeakProcessMemoryUsed", ctypes.c_size_t),
            ("PeakJobMemoryUsed", ctypes.c_size_t),
        ]

    kernel32 = ctypes.WinDLL("kernel32", use_last_error=True)
    kernel32.CreateJobObjectW.argtypes = [ctypes.c_void_p, wintypes.LPCWSTR]
    kernel32.CreateJobObjectW.restype = wintypes.HANDLE
    kernel32.SetInformationJobObject.argtypes = [
        wintypes.HANDLE, ctypes.c_int, ctypes.c_void_p, wintypes.DWORD,
    ]
    kernel32.SetInformationJobObject.restype = wintypes.BOOL
    kernel32.AssignProcessToJobObject.argtypes = [wintypes.HANDLE, wintypes.HANDLE]
    kernel32.AssignProcessToJobObject.restype = wintypes.BOOL
    kernel32.TerminateJobObject.argtypes = [wintypes.HANDLE, wintypes.UINT]
    kernel32.TerminateJobObject.restype = wintypes.BOOL
    kernel32.CloseHandle.argtypes = [wintypes.HANDLE]
    kernel32.CloseHandle.restype = wintypes.BOOL

    job = kernel32.CreateJobObjectW(None, None)
    if not job:
        raise ctypes.WinError(ctypes.get_last_error())
    information = ExtendedLimitInformation()
    information.BasicLimitInformation.LimitFlags = 0x2000  # JOB_OBJECT_LIMIT_KILL_ON_JOB_CLOSE
    if not kernel32.SetInformationJobObject(job, 9, ctypes.byref(information), ctypes.sizeof(information)):
        error = ctypes.WinError(ctypes.get_last_error())
        kernel32.CloseHandle(job)
        raise error
    return kernel32, job


def start_windows_job(command):
    kernel32, job = create_windows_job()
    process = None
    launcher = "import subprocess,sys; sys.stdin.readline(); sys.exit(subprocess.call(sys.argv[1:]))"
    try:
        process = subprocess.Popen(
            [sys.executable, "-c", launcher] + command,
            stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.STDOUT,
            text=True, errors="replace",
        )
        if not kernel32.AssignProcessToJobObject(job, process._handle):
            raise ctypes.WinError(ctypes.get_last_error())
        process.stdin.write("\n")
        process.stdin.close()
        return process, kernel32, job
    except Exception:
        if process is not None:
            try:
                if process.poll() is None:
                    try:
                        process.kill()
                    except OSError:
                        if process.poll() is None:
                            raise
            finally:
                kernel32.CloseHandle(job)
                process.wait()
        else:
            kernel32.CloseHandle(job)
        raise


def stop(process, job=None, kernel32=None):
    """Stop run-tests.php and the PHP processes it started."""
    if os.name == "nt":
        if job is not None:
            if not kernel32.TerminateJobObject(job, 1):
                raise ctypes.WinError(ctypes.get_last_error())
        elif process.poll() is None:
            subprocess.run(["taskkill", "/F", "/T", "/PID", str(process.pid)], capture_output=True, check=False)
        return
    # Signal the group even if run-tests.php already exited: a child can still hold stdout open.
    # The group ID cannot be reused while any member is alive.
    try:
        os.killpg(process.pid, signal.SIGKILL)
    except (ProcessLookupError, PermissionError):
        pass


def first_run_summary(log):
    """Return (executed, failed, borked) from a complete run-tests.php summary, or None."""
    data = Path(log).read_bytes()
    if data.startswith(b"\xff\xfe"):
        text = data.decode("utf-16-le", errors="replace")
    else:
        text = data.decode("utf-8-sig", errors="replace")
    # "Number of tests : <total> <executed>"; only the second count excludes skipped tests.
    counts = list(re.finditer(r"^Number of tests\s*:\s*\d+\s+(\d+)", text, re.M))
    failures = list(re.finditer(r"^Tests failed\s*:\s*(\d+)", text, re.M))
    timings = list(re.finditer(r"^Time taken[ \t]*:[ \t]*\d+(?:\.\d+)?[ \t]+seconds[ \t]*\r?$", text, re.M))
    summaries = [
        (count, failure, timing)
        for count in counts
        for failure in failures if failure.start() > count.start()
        for timing in timings if timing.start() > failure.start()
    ]
    if not summaries:
        return None
    count, failure, timing = max(summaries, key=lambda summary: summary[2].start())
    borked = re.findall(r"^Tests borked\s*:\s*(\d+)", text[failure.end():timing.start()], re.M)
    return int(count.group(1)), int(failure.group(1)), int(borked[-1]) if borked else 0


def print_output_line(line):
    encoding = getattr(sys.stdout, "encoding", None) or "utf-8"
    printable = line.encode(encoding, errors="backslashreplace").decode(encoding)
    print(printable, end="", flush=True)


def rerun(command, tests, timeout):
    """Run the tests, stream the output and return (tests reported as passed, timed out)."""
    kernel32 = job = None
    if os.name == "nt":
        process, kernel32, job = start_windows_job(command + tests)
    else:
        process = subprocess.Popen(command + tests, stdout=subprocess.PIPE, stderr=subprocess.STDOUT,
                                   text=True, errors="replace", start_new_session=True)
    expired = threading.Event()

    def on_timeout():
        expired.set()
        stop(process, job, kernel32)

    timer = threading.Timer(timeout, on_timeout)
    timer.start()
    reported = set()
    try:
        for line in process.stdout:
            match = PASS_LINE.match(line) or RETRY_PASS_LINE.match(line)
            if match:
                reported.add(normalize(match.group("test")))
            print_output_line(line)
        process.wait()
    finally:
        timer.cancel()
        timer.join()
        process.stdout.close()
        if job is not None:
            kernel32.CloseHandle(job)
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
    parser.add_argument("--log", help="first-run log; fail before retrying unless it has a complete summary "
                                      "with executed tests and no borked tests")
    parser.add_argument("command", nargs=argparse.REMAINDER, help="run-tests.php command, after --")
    args = parser.parse_args(argv)
    command = args.command[1:] if args.command[:1] == ["--"] else args.command
    if not command:
        parser.error("a run-tests.php command is required after --")

    if args.log:
        # A crashed, all-skipped or borked first run must fail; retries would otherwise hide it.
        summary = first_run_summary(args.log) if Path(args.log).is_file() else None
        if summary is None:
            print(f"##[error]{args.log} has no complete run-tests.php summary; the first test run did not finish.")
            return 1
        executed, failed, borked = summary
        if executed == 0:
            print(f"##[error]{args.log} reports no executed tests; every test was skipped.")
            return 1
        if borked:
            print(f"##[error]{args.log} reports {borked} borked test(s); fix them before results can pass.")
            return 1

    initial = failed_tests(args.dir)
    if args.log and len(initial) < failed:
        print(f"##[error]{args.log} reports {failed} failed test(s), but only {len(initial)} failure .diff file(s) exist.")
        return 1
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
