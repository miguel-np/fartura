import copy
from pathlib import Path
import tempfile
import unittest

from check_hardened_tools_scan import EXPECTED, PREFIX, compare_positive, verify


def tool_report():
    return {
        "SchemaVersion": 2, "Trivy": {"Version": "0.77.0"},
        "ArtifactType": "filesystem", "Results": [
            {
                "Type": "gobinary", "Target": PREFIX + name,
                "Packages": [{"Name": package, "Version": version}
                             for package, version in ({"stdlib": "v1.27.5"} | requirements).items()],
            } for name, requirements in EXPECTED.items()
        ],
    }


class ToolchainInventoryTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.directory = Path(self.temp.name)
        header = bytearray(b"\x7fELF\x02\x01\x01" + b"\0" * 13)
        header[18:20] = (62).to_bytes(2, "little")
        for name in EXPECTED:
            (self.directory / name).write_bytes(header)
        self.report = tool_report()

    def test_exact_native_clean_tools(self):
        verify(self.report, self.directory, "amd64")

    def test_wrong_architecture(self):
        with self.assertRaises(ValueError):
            verify(self.report, self.directory, "arm64")

    def test_missing_inventory_or_vulnerability(self):
        for key, value in (("Packages", []), ("Vulnerabilities", [{"Severity": "LOW"}])):
            with self.subTest(key=key):
                report = copy.deepcopy(self.report)
                report["Results"][0][key] = value
                with self.assertRaises(ValueError):
                    verify(report, self.directory, "amd64")

    def test_wrong_module_version(self):
        self.report["Results"][0]["Packages"][0]["Version"] = "v1.27.4"
        with self.assertRaises(ValueError):
            verify(self.report, self.directory, "amd64")

    def test_missing_tool(self):
        self.report["Results"].pop()
        with self.assertRaises(ValueError):
            verify(self.report, self.directory, "amd64")

    def test_positive_fixture_requires_identical_nonempty_findings(self):
        fixture = tool_report()
        fixture["Results"] = [fixture["Results"][-1]]
        with self.assertRaises(ValueError):
            compare_positive(fixture, fixture)
        fixture["Results"][0]["Vulnerabilities"] = [{
            "VulnerabilityID": "CVE-fixture", "PkgName": "stdlib",
            "InstalledVersion": "v1.27.4", "Severity": "HIGH",
        }]
        compare_positive(fixture, fixture)
        altered = copy.deepcopy(fixture)
        altered["Results"][0]["Vulnerabilities"][0]["Severity"] = "LOW"
        with self.assertRaises(ValueError):
            compare_positive(fixture, altered)


if __name__ == "__main__":
    unittest.main()
