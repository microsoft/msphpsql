#!/usr/bin/env python3
# Copyright (c) Microsoft Corporation. All rights reserved.
# Licensed under the MIT License.
"""Verify that native PHPT diagnostics remain valid JUnit failures."""

from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
import unittest
import xml.etree.ElementTree as ET


class PhptOutputTests(unittest.TestCase):
    def convert_failure(self, title, diagnostic):
        converter = Path(__file__).resolve().parents[1] / "functional" / "output.py"
        with tempfile.TemporaryDirectory() as directory:
            work = Path(directory)
            shutil.copyfile(converter, work / "output.py")
            test = work / "empty_tvp.phpt"
            test.with_suffix(".diff").write_text(diagnostic, encoding="utf-8")
            log = "========DIFF========\n{}\n========DONE========\nFAIL {} [{}] \n".format(
                diagnostic, title, test)
            (work / "native.log").write_text(log, encoding="utf-8")
            subprocess.run(
                [sys.executable, "-B", str(work / "output.py"), "--LOGFILENAME"],
                cwd=work, check=True, stdout=subprocess.PIPE, stderr=subprocess.PIPE)
            return ET.parse(work / "native.xml").getroot()

    def test_native_control_characters_remain_reported_failures(self):
        forbidden = [code for code in range(32) if code not in (9, 10, 13)] + [0xfffe, 0xffff]
        diagnostic = "Native diagnostic: " + "".join(chr(code) for code in forbidden)
        report = self.convert_failure("Empty TVP \x01", diagnostic)
        self.assertEqual(report.get("failures"), "1")
        failure = report.find("testcase/failure")
        self.assertEqual(failure.get("message"), "Failed in  Empty TVP \\u0001 ")
        self.assertEqual(
            failure.text.strip(),
            "Native diagnostic: " + "".join("\\u{:04x}".format(code) for code in forbidden))

    def test_xml_characters_and_whitespace_are_preserved(self):
        title = 'Empty TVP "dbo" & <schema>'
        diagnostic = 'Expected <table> & "rows"\n\tActual <empty>'
        report = self.convert_failure(title, diagnostic)
        self.assertEqual(report.get("failures"), "1")
        failure = report.find("testcase/failure")
        self.assertEqual(failure.get("message"), "Failed in  " + title + " ")
        self.assertEqual(failure.text.strip(), diagnostic)


if __name__ == "__main__":
    unittest.main()
