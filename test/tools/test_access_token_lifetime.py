#!/usr/bin/env python3
# Copyright (c) Microsoft Corporation. All rights reserved.
# Licensed under the MIT License.
"""Exercise the production token-cache code with observable allocation and handle teardown."""

import os
from pathlib import Path
import subprocess
import tempfile


def main():
    shared = Path(__file__).resolve().parents[2] / "source" / "shared"
    source = (shared / "core_conn.cpp").read_text(encoding="utf-8")
    cache = source[source.index("struct sqlsrv_token_cache_entry {"):source.index("// core_sqlsrv_connect\n")]
    # Exercise both teardown policies on each host without changing system-header platform macros.
    cache = cache.replace("#ifdef _WIN32", "#if TEST_WINDOWS_POOL_RETIREMENT")
    header = (shared / "core_sqlsrv.h").read_text(encoding="utf-8")
    start = header.index("inline uint64_t core_sqlsrv_hash_fnv1a_64(")
    hash_function = header[start:header.index("\n}", start) + 2]
    odbc_header = (shared / "msodbcsql.h").read_text(encoding="utf-8")
    start = odbc_header.index("typedef struct AccessToken\n")
    token_type = odbc_header[start:odbc_header.index("} ACCESSTOKEN;", start) + len("} ACCESSTOKEN;")]
    with tempfile.TemporaryDirectory() as tmp:
        work = Path(tmp)
        (work / "cache.inc").write_text(hash_function + "\n" + cache, encoding="utf-8")
        (work / "token.inc").write_text(token_type, encoding="utf-8")
        harness = Path(__file__).with_name("access_token_lifetime_test.cpp")
        for windows_pool in (0, 1):
            for unsigned_char in (False, True):
                print(f"Windows pool retirement: {windows_pool}, unsigned char: {unsigned_char}", flush=True)
                define = f"TEST_WINDOWS_POOL_RETIREMENT={windows_pool}"
                if os.name == "nt":
                    cmd = ["cl", "/nologo", "/EHsc", "/W4", "/WX", f"/I{tmp}", f"/D{define}",
                           str(harness), "/Fe:test.exe"]
                    if unsigned_char:
                        cmd.append("/J")
                else:
                    cmd = [os.environ.get("CXX", "c++"), "-std=c++11", "-Wall", "-Wextra", "-Werror",
                           "-funsigned-char" if unsigned_char else "-fsigned-char", f"-D{define}",
                           "-I", tmp, str(harness), "-o", "test"]
                subprocess.run(cmd, cwd=work, check=True)
                subprocess.run([work / ("test.exe" if os.name == "nt" else "test")], check=True)


if __name__ == "__main__":
    main()
