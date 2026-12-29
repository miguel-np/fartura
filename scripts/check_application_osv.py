#!/usr/bin/env python3
"""Independently check the immutable Composer and npm lock inventories with OSV."""

import argparse
import datetime
import json
from pathlib import Path
import re

from check_go_osv import API, query_batch, advisory_results

COMPOSER_NAME = re.compile(r"[a-z0-9_.-]+/[a-z0-9_.-]+")
NPM_NAME = re.compile(r"(?:@[a-zA-Z0-9_.-]+/)?[a-zA-Z0-9_.-]+")
VERSION = re.compile(r"v?[0-9][0-9A-Za-z.+-]*")


def inventory(composer, npm):
    packages = {}

    def add(ecosystem, name, version, scope):
        pattern = COMPOSER_NAME if ecosystem == "Packagist" else NPM_NAME
        if not isinstance(name, str) or not pattern.fullmatch(name):
            raise ValueError(f"Invalid or unsupported {ecosystem} package name")
        if not isinstance(version, str) or not VERSION.fullmatch(version):
            raise ValueError(f"Unsupported non-registry {ecosystem} version for {name}")
        packages.setdefault((ecosystem, name, version), set()).add(scope)

    for key in ("packages", "packages-dev"):
        records = composer[key]
        if not isinstance(records, list) or not records:
            raise ValueError(f"Missing Composer {key} inventory")
        for record in records:
            add("Packagist", record["name"], record["version"], key)

    records = npm.get("packages")
    if npm.get("lockfileVersion") != 3 or not isinstance(records, dict) or "" not in records:
        raise ValueError("Missing or unsupported npm lock inventory")
    for path, record in records.items():
        if not path:
            continue
        if not path.startswith("node_modules/") or record.get("link"):
            raise ValueError("Unsupported local npm lock entry")
        name = record.get("name") or path.rsplit("node_modules/", 1)[-1]
        add("npm", name, record["version"], "node-locked")
    if not any(key[0] == "npm" for key in packages):
        raise ValueError("Missing npm package versions")
    return packages


def check(packages, fetch=query_batch):
    queries = [{"package": {"ecosystem": ecosystem, "name": name}, "version": version}
               for ecosystem, name, version in sorted(packages)]
    findings = []
    for query, identifier in advisory_results(queries, fetch):
        key = (query["package"]["ecosystem"], query["package"]["name"], query["version"])
        findings.append({"ecosystem": key[0], "name": key[1], "version": key[2],
                         "scopes": sorted(packages[key]), "advisory": identifier})
    return {"checkedAt": datetime.datetime.now(datetime.timezone.utc).isoformat(), "source": API,
            "packageVersions": len(queries), "findings": findings}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("composer", type=Path)
    parser.add_argument("npm", type=Path)
    parser.add_argument("output", type=Path)
    args = parser.parse_args()
    try:
        packages = inventory(json.loads(args.composer.read_text()), json.loads(args.npm.read_text()))
        result = check(packages)
        args.output.write_text(json.dumps(result, indent=2) + "\n")
        print(f"OSV: {result['packageVersions']} Composer/npm locked package versions; {len(result['findings'])} advisory records.")
        if result["findings"]:
            for finding in result["findings"]:
                print(f"{finding['ecosystem']} {finding['name']} {finding['version']}: {finding['advisory']}")
            parser.exit(1, "Known application lock advisories detected by OSV.\n")
    except (OSError, ValueError, KeyError, TypeError, AttributeError) as error:
        parser.exit(1, f"Application advisory check rejected: {error}\n")


if __name__ == "__main__":
    main()
