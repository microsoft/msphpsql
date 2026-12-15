#!/usr/bin/env python3
"""Exercise production binding ownership and streaming cleanup with injected ODBC failures."""

import os
from pathlib import Path
import subprocess
import tempfile


def main():
    root = Path(__file__).resolve().parents[2]
    source = (root / "source" / "shared" / "core_stmt.cpp").read_text(encoding="utf-8")
    start = source.index("bool core_sqlsrv_send_stream_packet(")
    function = source[start:source.index("\n}", start) + 2]
    lifecycle_start = source.index("// No PHP allocations or values may enter this quarantine:")
    lifecycle_end = source.index("void sqlsrv_stmt::release_bound_handle()")
    lifecycle = source[lifecycle_start:source.index("\n}", lifecycle_end) + 2]
    binding_start = source.index("void sqlsrv_param::bind_param(")
    binding_end = source.index("void sqlsrv_param::update_binding()")
    binding = source[binding_start:source.index("\n}", binding_end) + 2]
    header = (root / "source" / "shared" / "core_sqlsrv.h").read_text(encoding="utf-8")
    start = header.index("struct sqlsrv_param_binding\n")
    binding_type = header[start:header.index("\n};", start) + 3]
    start = header.index("    virtual void detach_binding()")
    detach_binding = header[start:header.index("\n    }", start) + 6].replace("virtual ", "", 1)
    start = source.index("SQLRETURN core_sqlsrv_execute(")
    start = source.index("    catch( core::CoreException& e ) {", start)
    automatic_cleanup = source[source.index("\n", start):source.index("\n    }\n}", start)]
    stmt_source = (root / "source" / "sqlsrv" / "stmt.cpp").read_text(encoding="utf-8")
    start = stmt_source.index("PHP_FUNCTION( sqlsrv_cancel )")
    cancel_function = stmt_source[start:stmt_source.index("\n}", start) + 2]
    conn_source = (root / "source" / "shared" / "core_conn.cpp").read_text(encoding="utf-8")
    start = conn_source.index("void core_sqlsrv_close(")
    close_function = conn_source[start:conn_source.index("\n}", start) + 2]
    with tempfile.TemporaryDirectory() as tmp:
        work = Path(tmp)
        (work / "streaming_cleanup.inc").write_text(function, encoding="utf-8")
        (work / "streaming_cancel.inc").write_text(cancel_function, encoding="utf-8")
        (work / "streaming_lifecycle.inc").write_text(lifecycle, encoding="utf-8")
        (work / "streaming_binding.inc").write_text(binding, encoding="utf-8")
        (work / "streaming_binding_type.inc").write_text(binding_type, encoding="utf-8")
        (work / "streaming_binding_detach.inc").write_text(detach_binding, encoding="utf-8")
        (work / "streaming_execute_error.inc").write_text(automatic_cleanup, encoding="utf-8")
        (work / "streaming_connection_close.inc").write_text(close_function, encoding="utf-8")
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
