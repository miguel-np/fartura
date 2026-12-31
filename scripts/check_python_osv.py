#!/usr/bin/env python3
"""Check exact CI emulator lock against the scanned Python inventory and OSV."""
import argparse
import json
from pathlib import Path
import re

from check_application_osv import check

LOCK = re.compile(r"([a-z0-9._-]+)(?:\[server\])?==([0-9][0-9A-Za-z.+-]*) --hash=sha256:[0-9a-f]{64}")
NAME = re.compile(r"[A-Za-z0-9._-]+")
VERSION = re.compile(r"[0-9][0-9A-Za-z.+-]*")


def normalize(name):
    if not isinstance(name, str) or not NAME.fullmatch(name):
        raise ValueError("Invalid Python package name")
    return re.sub(r"[-_.]+", "-", name).lower()


def lock_inventory(contents):
    expected = {}
    for line in contents.splitlines():
        if not line.strip() or line.startswith("#"):
            continue
        match = LOCK.fullmatch(line)
        if not match:
            raise ValueError("Invalid or unpinned wheel lock entry")
        name, version = normalize(match[1]), match[2]
        if name in expected:
            raise ValueError("Duplicate wheel lock entry")
        expected[name] = version
    if expected.get("moto") != "5.2.7":
        raise ValueError("Missing or unexpected locked Moto release")
    return expected


def inventory(report, expected):
    packages = {}
    found = {}
    for result in report["Results"]:
        if result.get("Type") != "python-pkg":
            continue
        for package in result["Packages"]:
            name, version = normalize(package["Name"]), package["Version"]
            if not isinstance(version, str) or not VERSION.fullmatch(version):
                raise ValueError("Invalid Python package version")
            if name in found and found[name] != version:
                raise ValueError("Conflicting installed Python package versions")
            found[name] = version
            packages.setdefault(("PyPI", name, version), set()).add("scanned-image")
    if found != expected:
        raise ValueError(f"Python inventory differs from lock: missing={sorted(expected.keys() - found.keys())}, "
                         f"extra={sorted(found.keys() - expected.keys())}, "
                         f"changed={sorted(n for n in found.keys() & expected.keys() if found[n] != expected[n])}")
    return packages


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("report", type=Path)
    parser.add_argument("lock", type=Path)
    parser.add_argument("output", type=Path)
    args = parser.parse_args()
    try:
        packages = inventory(json.loads(args.report.read_text()), lock_inventory(args.lock.read_text()))
        result = check(packages)
        args.output.write_text(json.dumps(result, indent=2) + "\n")
        print(f"OSV: {result['packageVersions']} locked and scanned Python packages; {len(result['findings'])} advisory records.")
        if result["findings"]:
            for finding in result["findings"]:
                print(f"{finding['name']} {finding['version']}: {finding['advisory']}")
            parser.exit(1, "Known Python advisories detected by OSV.\n")
    except (OSError, ValueError, KeyError, TypeError, AttributeError) as error:
        parser.exit(1, f"Python advisory check rejected: {error}\n")


if __name__ == "__main__":
    main()
