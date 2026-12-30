import copy
from pathlib import Path
import tempfile
import unittest

from check_hardened_tools_scan import EXPECTED, PREFIX, verify_positive, verify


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

    def test_k6_binary_must_be_present_with_approved_modules(self):
        without = copy.deepcopy(self.report)
        without["Results"] = [item for item in without["Results"] if item["Target"] != PREFIX + "k6"]
        with self.assertRaises(ValueError):
            verify(without, self.directory, "amd64")
        altered = copy.deepcopy(self.report)
        k6 = next(item for item in altered["Results"] if item["Target"] == PREFIX + "k6")
        net = next(item for item in k6["Packages"] if item["Name"] == "golang.org/x/net")
        net["Version"] = "v0.62.0"
        with self.assertRaises(ValueError):
            verify(altered, self.directory, "amd64")

    def test_patched_otlp_exporters_are_required(self):
        exporters = {
            "docker-compose": (
                "otlpmetric/otlpmetricgrpc", "otlpmetric/otlpmetrichttp",
                "otlptrace", "otlptrace/otlptracegrpc", "otlptrace/otlptracehttp",
            ),
            "trivy": ("otlpmetric/otlpmetricgrpc", "otlptrace", "otlptrace/otlptracegrpc"),
        }
        for tool, modules in exporters.items():
            for module in modules:
                package = "go.opentelemetry.io/otel/exporters/otlp/" + module
                for version in (None, "v1.46.0" if tool == "docker-compose" else "v1.47.0"):
                    with self.subTest(tool=tool, package=package, version=version):
                        report = copy.deepcopy(self.report)
                        entry = next(item for item in report["Results"] if item["Target"] == PREFIX + tool)
                        entry["Packages"] = [item for item in entry["Packages"] if item["Name"] != package]
                        if version:
                            entry["Packages"].append({"Name": package, "Version": version})
                        with self.assertRaisesRegex(ValueError, "unexpected component"):
                            verify(report, self.directory, "amd64")

    def test_positive_fixture_requires_known_vulnerable_package_and_finding(self):
        fixture = tool_report()
        fixture["Results"] = [item for item in fixture["Results"] if item["Target"] == PREFIX + "trivy"]
        fixture["Results"][0]["Packages"] = [
            {"Name": "stdlib", "Version": "v1.27.4"},
            {"Name": "golang.org/x/net", "Version": "v0.62.0"},
        ]
        with self.assertRaises(ValueError):
            verify_positive(fixture)
        fixture["Results"][0]["Vulnerabilities"] = [{
            "VulnerabilityID": "CVE-2026-97044", "PkgName": "stdlib",
            "InstalledVersion": "v1.27.4", "Severity": "HIGH",
        }]
        verify_positive(fixture)
        altered = copy.deepcopy(fixture)
        altered["Results"][0]["Vulnerabilities"][0]["Severity"] = "LOW"
        with self.assertRaises(ValueError):
            verify_positive(altered)
        altered = copy.deepcopy(fixture)
        altered["Results"][0]["Packages"][0]["Version"] = "v1.27.5"
        with self.assertRaises(ValueError):
            verify_positive(altered)


if __name__ == "__main__":
    unittest.main()
