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
RETRY_ID = "GHSA-fjhj-hvgg-j937"
TRACE_MODULE = "go.opentelemetry.io/otel/exporters/otlp/otlptrace"
REVIEWED_URL = ("https://raw.githubusercontent.com/github/advisory-database/main/"
                f"advisories/github-reviewed/2026/12/{RETRY_ID}/{RETRY_ID}.json")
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
    return read_json(request)


def read_json(request):
    for attempt in range(3):
        try:
            with urllib.request.urlopen(request, timeout=30) as response:
                if response.geturl() != request.full_url:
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


def confirms_historical_range(record):
    """Match only the reviewed historical module entry, including its upper bound."""
    if record["id"] != RETRY_ID or "CVE-2026-162186" not in record["aliases"]:
        return False
    matches = [item for item in record["affected"] if item["package"]["name"] == TRACE_MODULE]
    if len(matches) != 1 or matches[0]["package"]["ecosystem"] != "Go":
        return False
    entry = matches[0]
    return (entry.get("database_specific", {}).get("last_known_affected_version_range") == "< 1.3.0"
            and entry.get("ranges") in [
                [{"type": kind, "events": [{"introduced": "1.0.0-RC1"}]}]
                for kind in ("ECOSYSTEM", "SEMVER")
            ]
            and not entry.get("versions"))


def blocking_findings(result, read=read_json):
    """Preserve raw OSV findings and record the evidence for non-applicability."""
    blocking = []
    result["outOfRange"] = []
    for finding in result["findings"]:
        # Retry handling moved to separate exporters. Their own findings always block.
        if (finding["advisory"], finding["module"], finding["version"]) == (RETRY_ID, TRACE_MODULE, "v1.48.0"):
            sources = [f"https://api.osv.dev/v1/vulns/{RETRY_ID}", REVIEWED_URL]
            if all(confirms_historical_range(read(urllib.request.Request(url))) for url in sources):
                result["outOfRange"].append({**finding, "affectedRange": "< 1.3.0", "sources": sources})
                continue
        blocking.append(finding)
    return blocking


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("report", type=Path)
    parser.add_argument("output", type=Path)
    parser.add_argument("--required", action="store_true", help="Require at least one Go module inventory")
    args = parser.parse_args()
    try:
        linked = inventory(json.loads(args.report.read_text(encoding="utf-8")), args.required)
        result = check(linked)
        blocking = blocking_findings(result)
        args.output.write_text(json.dumps(result, indent=2) + "\n", encoding="utf-8")
        print(f"OSV: {result['moduleVersions']} Go module versions; {len(result['findings'])} advisory records.")
        for finding in result["outOfRange"]:
            print(f"{finding['module']} {finding['version']}: {finding['advisory']} outside {finding['affectedRange']}")
        if blocking:
            for finding in blocking:
                print(f"{finding['module']} {finding['version']}: {finding['advisory']}")
            parser.exit(1, "Known Go advisories detected by OSV.\n")
    except (OSError, ValueError, KeyError, TypeError, AttributeError) as error:
        parser.exit(1, f"Go advisory check rejected: {error}\n")


if __name__ == "__main__":
    main()
