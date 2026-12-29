#!/usr/bin/env python3
"""Check that each expected native Go tool was fully scanned and has no findings."""

import argparse
import json
from pathlib import Path

MACHINE = {"amd64": 62, "arm64": 183}
EXPECTED = {
    "actionlint": {
        "github.com/rhysd/actionlint": "v1.7.12",
        "golang.org/x/sys": "v0.51.0",
    },
    "gitleaks": {
        "github.com/zricethezav/gitleaks/v8": "v8.30.1",
        "github.com/klauspost/compress": "v1.20.2",
        "github.com/nwaples/rardecode/v2": "v2.4.6",
        "github.com/ulikunitz/xz": "v0.5.18",
        "golang.org/x/crypto": "v0.62.0",
        "golang.org/x/sys": "v0.51.0",
        "golang.org/x/text": "v0.45.0",
    },
    "docker-compose": {
        "github.com/docker/compose/v5": "v5.8.1",
        "go.opentelemetry.io/otel/sdk": "v1.48.0",
        "go.opentelemetry.io/otel/trace": "v1.48.0",
        "golang.org/x/net": "v0.65.0",
        "golang.org/x/crypto": "v0.62.0",
    },
    "trivy": {
        "github.com/aquasecurity/trivy": "v0.77.0",
        "golang.org/x/net": "v0.65.0",
    },
}
PREFIX = "usr/local/bin/"


def report_results(report):
    if report.get("SchemaVersion") != 2 or report.get("Trivy", {}).get("Version") != "0.77.0":
        raise ValueError("unexpected scanner report version")
    if report.get("ArtifactType") != "filesystem":
        raise ValueError("not a root filesystem binary scan")
    items = report.get("Results")
    if not isinstance(items, list) or not items:
        raise ValueError("binary inventory missing")
    if any(item.get("Type") != "gobinary" or not item.get("Packages") for item in items):
        raise ValueError("incomplete or unexpected binary inventory")
    indexed = {item["Target"]: item for item in items}
    if len(indexed) != len(items):
        raise ValueError("duplicate binary inventory")
    return indexed


def verify(report, tool_directory, architecture):
    indexed = report_results(report)
    if set(indexed) != {PREFIX + name for name in EXPECTED}:
        raise ValueError("missing or unexpected tools")
    for name, requirements in EXPECTED.items():
        with (tool_directory / name).open("rb") as stream:
            header = stream.read(20)
        if (len(header) < 20 or header[:7] != b"\x7fELF\x02\x01\x01"
                or int.from_bytes(header[18:20], "little") != MACHINE[architecture]):
            raise ValueError(f"{name}: unexpected native ELF architecture")
        item = indexed[PREFIX + name]
        if item.get("Vulnerabilities"):
            raise ValueError(f"{name}: vulnerability findings")
        packages = {package["Name"]: package["Version"] for package in item["Packages"]}
        if len(packages) != len(item["Packages"]):
            raise ValueError(f"{name}: ambiguous package inventory")
        for package, version in ({"stdlib": "v1.27.5"} | requirements).items():
            permitted = (version, version + "+dirty") if package == next(iter(requirements)) else (version,)
            if packages.get(package) not in permitted:
                raise ValueError(f"{name}: unexpected component {package}")
        print(f"Hardened {name} ({architecture}): {len(packages)} package records, zero vulnerabilities.")


def findings(report):
    indexed = report_results(report)
    return {(target, v["VulnerabilityID"], v["PkgName"], v["InstalledVersion"], v["Severity"])
            for target, item in indexed.items() for v in (item.get("Vulnerabilities") or [])}


def compare_positive(reference, rebuilt):
    expected_targets = {PREFIX + "trivy"}
    if set(report_results(reference)) != expected_targets or set(report_results(rebuilt)) != expected_targets:
        raise ValueError("unexpected positive fixture inventory")
    original = findings(reference)
    if not original or original != findings(rebuilt):
        raise ValueError("rebuilt scanner did not reproduce the reference findings")
    print(f"Positive scanner fixture reproduced {len(original)} vulnerability records.")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    sub = parser.add_subparsers(dest="command", required=True)
    clean = sub.add_parser("verify")
    clean.add_argument("report", type=Path)
    clean.add_argument("tools", type=Path)
    clean.add_argument("arch", choices=MACHINE)
    positive = sub.add_parser("compare-positive")
    positive.add_argument("reference", type=Path)
    positive.add_argument("rebuilt", type=Path)
    args = parser.parse_args()
    try:
        if args.command == "verify":
            verify(json.loads(args.report.read_text()), args.tools, args.arch)
        else:
            compare_positive(json.loads(args.reference.read_text()), json.loads(args.rebuilt.read_text()))
    except (OSError, ValueError, TypeError, KeyError, AttributeError) as error:
        parser.exit(1, f"Hardened toolchain rejected: {error}\n")


if __name__ == "__main__":
    main()
