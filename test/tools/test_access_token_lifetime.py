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
    cache = source[source.index("struct TokenCacheEntry {"):source.index("// core_sqlsrv_connect\n")]
    header = (shared / "core_sqlsrv.h").read_text(encoding="utf-8")
    start = header.index("inline uint64_t core_sqlsrv_hash_fnv1a_64(")
    hash_function = header[start:header.index("\n}", start) + 2]
    with tempfile.TemporaryDirectory() as tmp:
        work = Path(tmp)
        (work / "cache.inc").write_text(hash_function + "\nnamespace {\n" + cache, encoding="utf-8")
        harness = Path(__file__).with_name("access_token_lifetime_test.cpp")
        if os.name == "nt":
            cmd = ["cl", "/nologo", "/EHsc", "/W4", "/WX", f"/I{tmp}", str(harness), "/Fe:test.exe"]
        else:
            cmd = [os.environ.get("CXX", "c++"), "-std=c++11", "-Wall", "-Wextra", "-Werror",
                   "-I", tmp, str(harness), "-o", "test"]
        subprocess.run(cmd, cwd=work, check=True)
        subprocess.run([work / ("test.exe" if os.name == "nt" else "test")], check=True)


if __name__ == "__main__":
    main()
