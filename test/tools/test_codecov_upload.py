#!/usr/bin/env python3
"""Exercise the Azure Codecov step with an inert uploader and no network."""

import hashlib
import os
from pathlib import Path
import re
import subprocess
import tempfile
import textwrap
import unittest


PIPELINE = Path(__file__).resolve().parents[2] / "azure-pipelines.yml"
UPLOADER = '#!/bin/bash\nprintf "%s\\n" "$@" > upload-args\nexit "$UPLOAD_STATUS"\n'
MOCK_COMMANDS = """
curl() {
    printf '%s\\n' "$@" > curl-args
    local destination=codecov
    while (( $# )); do
        if [[ "$1" == --output ]]; then
            destination=$2
            shift
        fi
        shift
    done
    printf '%s\\n' "$destination" > download-path
    cp "$FIXTURE" "$destination"
    return "$DOWNLOAD_STATUS"
}
chmod() {
    : > chmod-called
    command chmod "$@"
}
"""


class CodecovUploadTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        pipeline = PIPELINE.read_text(encoding="utf-8")
        end = pipeline.index("    displayName: 'Upload coverage to Codecov'")
        start = pipeline.rindex("  - script: |\n", 0, end) + len("  - script: |\n")
        cls.script = textwrap.dedent(pipeline[start:end])

    def run_step(self, *, corrupt=False, download_status=0, upload_status=0):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            fixture = root / "fixture"
            fixture.write_text(UPLOADER + ("# changed\n" if corrupt else ""), encoding="utf-8")
            digest = hashlib.sha256(UPLOADER.encode()).hexdigest()
            script, replacements = re.subn(r"\b[0-9a-f]{64}\b", digest, self.script)
            self.assertEqual(replacements, 1)
            result = subprocess.run(
                ["bash", "--noprofile", "--norc", "-s"],
                input=MOCK_COMMANDS + script,
                text=True,
                cwd=root,
                capture_output=True,
                env={
                    **os.environ,
                    "CODECOV_TOKEN": "fixture token",
                    "DOWNLOAD_STATUS": str(download_status),
                    "FIXTURE": str(fixture),
                    "UPLOAD_STATUS": str(upload_status),
                },
                timeout=10,
            )
            upload_args = root / "upload-args"
            args = None
            if upload_args.exists():
                args = upload_args.read_text(encoding="utf-8").splitlines()
            download_path = root / "download-path"
            self.assertTrue(download_path.exists(), result.stdout + result.stderr)
            destination = download_path.read_text(encoding="utf-8").strip()
            curl_args = (root / "curl-args").read_text(encoding="utf-8").splitlines()
            self.assertEqual(
                curl_args,
                [
                    "--fail",
                    "--silent",
                    "--show-error",
                    "--location",
                    "--proto",
                    "=https",
                    "--proto-redir",
                    "=https",
                    "https://cli.codecov.io/v11.4.0/linux/codecov",
                    "--output",
                    destination,
                ],
            )
            download_dir = (root / destination).parent
            self.assertEqual(download_dir.parent, root)
            self.assertFalse(download_dir.exists(), "temporary directory remains")
            return result, args, (root / "chmod-called").exists()

    def test_verified_uploader_runs_with_existing_arguments(self):
        result, args, chmod_called = self.run_step()
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(
            args,
            [
                "upload-process",
                "--fail-on-error",
                "--disable-search",
                "--git-service", "github",
                "-t", "fixture token",
                "-n", "merged",
                "-f", "coverage.xml",
            ],
        )
        self.assertTrue(chmod_called)

    def test_bad_checksum_stops_upload(self):
        result, args, chmod_called = self.run_step(corrupt=True)
        self.assertNotEqual(result.returncode, 0)
        self.assertIsNone(args)
        self.assertFalse(chmod_called)

    def test_failed_download_stops_upload_even_if_bytes_match(self):
        result, args, chmod_called = self.run_step(download_status=22)
        self.assertEqual(result.returncode, 22)
        self.assertIsNone(args)
        self.assertFalse(chmod_called)

    def test_upload_failure_is_propagated(self):
        result, args, chmod_called = self.run_step(upload_status=7)
        self.assertEqual(result.returncode, 7)
        self.assertIsNotNone(args)
        self.assertTrue(chmod_called)


if __name__ == "__main__":
    unittest.main()
