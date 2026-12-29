#!/usr/bin/env python3
"""Check actual Go binary inventories against the independent OSV advisory API."""

import argparse
import datetime
import json
from pathlib import Path
import time
import urllib.error
import urllib.request

API = "https://api.osv.dev/v1/querybatch"
BATCH_SIZE = 100
MAX_RESPONSE = 4 * 1024 * 1024


def inventory(data, required):
    if data.get("SchemaVersion") != 2 or not isinstance(data.get("Results"), list):
        raise ValueError("Invalid scanner report")
    linked = {}
    for result in data["Results"]:
        if result.get("Type") != "gobinary":
            continue
        records = result.get("Packages")
        if not isinstance(records, list) or not records:
            raise ValueError("Missing Go binary module inventory")
        target = result["Target"]
        if not isinstance(target, str) or not target:
            raise ValueError("Invalid Go inventory target")
        for package in records:
            name, version = package["Name"], package["Version"]
            if not isinstance(name, str) or not name or not isinstance(version, str) or not version.startswith("v"):
                raise ValueError("Invalid Go module name or version")
            # Native source builds append +dirty to their upstream module version.
            version = version.removesuffix("+dirty")
            linked.setdefault((name, version), set()).add(target)
    if required and not linked:
        raise ValueError("Expected Go binary inventory is missing")
    return linked


def query_batch(queries):
    request = urllib.request.Request(API, data=json.dumps({"queries": queries}).encode(),
                                     headers={"Content-Type": "application/json", "User-Agent": "Fartura-Go-OSV-check"})
    for attempt in range(3):
        try:
            with urllib.request.urlopen(request, timeout=30) as response:
                if response.geturl() != API:
                    raise ValueError("Unexpected OSV API redirect")
                raw = response.read(MAX_RESPONSE + 1)
            if len(raw) > MAX_RESPONSE:
                raise ValueError("OSV response exceeds size limit")
            return json.loads(raw)
        except (urllib.error.URLError, TimeoutError):
            if attempt == 2:
                raise
            time.sleep(2**attempt)
    raise AssertionError("Unreachable")


def advisory_results(queries, fetch=query_batch):
    """Return validated query/advisory pairs; reject incomplete responses."""
    for start in range(0, len(queries), BATCH_SIZE):
        batch = queries[start:start + BATCH_SIZE]
        results = fetch(batch).get("results")
        if not isinstance(results, list) or len(results) != len(batch):
            raise ValueError("Incomplete OSV batch response")
        for query, result in zip(batch, results, strict=True):
            if not isinstance(result, dict) or result.get("next_page_token") or set(result) - {"vulns", "next_page_token"}:
                raise ValueError("Incomplete or unexpected OSV result")
            vulnerabilities = result.get("vulns", [])
            if not isinstance(vulnerabilities, list):
                raise ValueError("Invalid OSV vulnerability list")
            for record in vulnerabilities:
                identifier = record["id"]
                if not isinstance(identifier, str) or not identifier:
                    raise ValueError("Invalid OSV advisory ID")
                yield query, identifier


def check(linked, fetch=query_batch):
    queries = [{"package": {"ecosystem": "Go", "name": name}, "version": version}
               for name, version in sorted(linked)]
    findings = []
    for query, identifier in advisory_results(queries, fetch):
        name, version = query["package"]["name"], query["version"]
        findings.append({"module": name, "version": version, "targets": sorted(linked[(name, version)]),
                         "advisory": identifier})
    return {"checkedAt": datetime.datetime.now(datetime.timezone.utc).isoformat(),
            "source": API, "moduleVersions": len(queries), "findings": findings}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("report", type=Path)
    parser.add_argument("output", type=Path)
    parser.add_argument("--required", action="store_true", help="Require at least one Go module inventory")
    args = parser.parse_args()
    try:
        linked = inventory(json.loads(args.report.read_text(encoding="utf-8")), args.required)
        result = check(linked)
        args.output.write_text(json.dumps(result, indent=2) + "\n", encoding="utf-8")
        print(f"OSV: {result['moduleVersions']} Go module versions; {len(result['findings'])} advisory records.")
        if result["findings"]:
            for finding in result["findings"]:
                print(f"{finding['module']} {finding['version']}: {finding['advisory']}")
            parser.exit(1, "Known Go advisories detected by OSV.\n")
    except (OSError, ValueError, KeyError, TypeError, AttributeError) as error:
        parser.exit(1, f"Go advisory check rejected: {error}\n")


if __name__ == "__main__":
    main()
