#!/usr/bin/env python3
"""Exercise production streaming error cleanup with failing ODBC cancellation."""

import os
from pathlib import Path
import subprocess
import tempfile


def main():
    root = Path(__file__).resolve().parents[2]
    source = (root / "source" / "shared" / "core_stmt.cpp").read_text(encoding="utf-8")
    start = source.index("bool core_sqlsrv_send_stream_packet(")
    function = source[start:source.index("\n}", start) + 2]
    stmt_source = (root / "source" / "sqlsrv" / "stmt.cpp").read_text(encoding="utf-8")
    start = stmt_source.index("PHP_FUNCTION( sqlsrv_cancel )")
    cancel_function = stmt_source[start:stmt_source.index("\n}", start) + 2]
    with tempfile.TemporaryDirectory() as tmp:
        work = Path(tmp)
        (work / "streaming_cleanup.inc").write_text(function, encoding="utf-8")
        (work / "streaming_cancel.inc").write_text(cancel_function, encoding="utf-8")
        harness = Path(__file__).with_name("streaming_error_cleanup_test.cpp")
        if os.name == "nt":
            command = ["cl", "/nologo", "/EHsc", "/W4", "/WX", f"/I{tmp}",
                       str(harness), "/Fe:test.exe"]
        else:
            command = [os.environ.get("CXX", "c++"), "-std=c++11", "-Wall", "-Wextra", "-Werror",
                       "-I", tmp, str(harness), "-o", "test"]
        subprocess.run(command, cwd=work, check=True)
        subprocess.run([work / ("test.exe" if os.name == "nt" else "test")], check=True)


if __name__ == "__main__":
    main()
