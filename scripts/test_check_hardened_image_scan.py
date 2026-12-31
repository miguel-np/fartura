import copy
import unittest

from check_hardened_image_scan import verify


class HardenedImageScanTest(unittest.TestCase):
    def setUp(self):
        self.image_id = "sha256:" + "a" * 64
        self.report = {
            "SchemaVersion": 2,
            "ArtifactType": "container_image",
            "Trivy": {"Version": "0.77.0"},
            "Metadata": {"ImageID": self.image_id, "ImageConfig": {"os": "linux", "architecture": "amd64"}, "OS": {"Family": "alpine"}},
            "Results": [
                {"Class": "os-pkgs", "Type": "alpine", "Packages": [{"Name": "busybox", "Version": "1.37.0"}]},
                {"Target": "usr/bin/caddy", "Type": "gobinary", "Packages": [
                    {"Name": "github.com/caddyserver/caddy/v2", "Version": "v2.11.9+dirty"},
                    {"Name": "github.com/go-jose/go-jose/v4", "Version": "v4.1.9"},
                    {"Name": "stdlib", "Version": "v1.27.5"},
                    {"Name": "go.opentelemetry.io/otel/exporters/otlp/otlplog/otlploggrpc", "Version": "v0.24.0"},
                    {"Name": "go.opentelemetry.io/otel/exporters/otlp/otlplog/otlploghttp", "Version": "v0.24.0"},
                    {"Name": "go.opentelemetry.io/otel/exporters/otlp/otlpmetric/otlpmetricgrpc", "Version": "v1.48.0"},
                    {"Name": "go.opentelemetry.io/otel/exporters/otlp/otlpmetric/otlpmetrichttp", "Version": "v1.48.0"},
                    {"Name": "go.opentelemetry.io/otel/exporters/otlp/otlptrace", "Version": "v1.48.0"},
                    {"Name": "go.opentelemetry.io/otel/exporters/otlp/otlptrace/otlptracegrpc", "Version": "v1.48.0"},
                    {"Name": "go.opentelemetry.io/otel/exporters/otlp/otlptrace/otlptracehttp", "Version": "v1.48.0"},
                ]},
            ],
        }

    def test_exact_image_and_inventory(self):
        self.assertEqual(11, verify(self.report, "caddy", self.image_id, "amd64"))

    def test_empty_or_wrong_inventory_is_rejected(self):
        for mutation in ("os", "binary", "wrong-image", "wrong-arch", "wrong-scanner", "wrong-artifact", "old-module", "wrong-go"):
            with self.subTest(mutation=mutation):
                report = copy.deepcopy(self.report)
                if mutation == "os":
                    report["Results"][0]["Packages"] = []
                elif mutation == "binary":
                    report["Results"].pop()
                elif mutation == "wrong-image":
                    report["Metadata"]["ImageID"] = "sha256:" + "b" * 64
                elif mutation == "wrong-arch":
                    report["Metadata"]["ImageConfig"]["architecture"] = "arm64"
                elif mutation == "wrong-scanner":
                    report["Trivy"]["Version"] = "0.70.0"
                elif mutation == "wrong-artifact":
                    report["ArtifactType"] = "filesystem"
                elif mutation == "old-module":
                    report["Results"][1]["Packages"].append({"Name": "github.com/go-jose/go-jose/v3", "Version": "v3.0.5"})
                else:
                    report["Results"][1]["Packages"][2]["Version"] = "v1.27.3"
                with self.assertRaises(ValueError):
                    verify(report, "caddy", self.image_id, "amd64")

    def test_caddy_requires_patched_otlp_exporters(self):
        for package in self.report["Results"][1]["Packages"][3:]:
            old = "v0.22.0" if package["Version"] == "v0.24.0" else "v1.46.0"
            for version in (None, old):
                with self.subTest(package=package["Name"], version=version):
                    report = copy.deepcopy(self.report)
                    binary = report["Results"][1]
                    binary["Packages"] = [item for item in binary["Packages"] if item["Name"] != package["Name"]]
                    if version:
                        binary["Packages"].append({"Name": package["Name"], "Version": version})
                    with self.assertRaisesRegex(ValueError, "unexpected binary component"):
                        verify(report, "caddy", self.image_id, "amd64")

    def test_application_requires_composer_inventory(self):
        report = copy.deepcopy(self.report)
        report["Results"].pop()
        with self.assertRaises(ValueError):
            verify(report, "app", self.image_id, "amd64")
        report["Results"].append({"Type": "composer-vendor", "Packages": [{"Name": "symfony/framework-bundle", "Version": "v7.4.27"}]})
        self.assertEqual(2, verify(report, "app", self.image_id, "amd64"))

    def test_load_storage_requires_python_inventory_and_blocks_every_finding(self):
        report = copy.deepcopy(self.report)
        report["Results"].pop()
        with self.assertRaisesRegex(ValueError, "Moto Python"):
            verify(report, "load-storage", self.image_id, "amd64")
        report["Results"].append({"Type": "python-pkg", "Packages": [
            {"Name": "moto", "Version": "5.1.18"},
            {"Name": "werkzeug", "Version": "3.1.0"},
        ]})
        self.assertEqual(3, verify(report, "load-storage", self.image_id, "amd64"))
        report["Results"][1]["Vulnerabilities"] = [{"Severity": "LOW"}]
        with self.assertRaises(ValueError):
            verify(report, "load-storage", self.image_id, "amd64")

    def test_postgres_requires_patched_gosu(self):
        report = copy.deepcopy(self.report)
        report["Results"][1] = {"Target": "usr/local/bin/gosu", "Type": "gobinary", "Packages": [
            {"Name": "github.com/tianon/gosu", "Version": "v0.0.0-20261025094355-29b939aa5bd4+dirty"},
            {"Name": "golang.org/x/sys", "Version": "v0.51.0"},
            {"Name": "stdlib", "Version": "v1.27.5"},
        ]}
        self.assertEqual(4, verify(report, "postgres", self.image_id, "amd64"))
        report["Results"][1]["Packages"][1]["Version"] = "v0.1.0"
        with self.assertRaises(ValueError):
            verify(report, "postgres", self.image_id, "amd64")

    def test_even_low_or_unknown_findings_fail(self):
        for severity in ("LOW", "UNKNOWN", "CRITICAL"):
            with self.subTest(severity=severity):
                report = copy.deepcopy(self.report)
                report["Results"][0]["Vulnerabilities"] = [{"Severity": severity}]
                with self.assertRaises(ValueError):
                    verify(report, "caddy", self.image_id, "amd64")


if __name__ == "__main__":
    unittest.main()
