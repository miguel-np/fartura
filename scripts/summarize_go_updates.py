#!/usr/bin/env python3
"""Summarize external Go lock graphs without treating newer versions as CVEs."""

import argparse
import json
from pathlib import Path

from check_go_osv import check as check_osv

LOCKS = ("caddy", "postgres", "actionlint", "compose", "gitleaks", "trivy", "k6")


def modules(text):
    decoder = json.JSONDecoder()
    result = []
    while text.strip():
        item, end = decoder.raw_decode(text.lstrip())
        text = text.lstrip()[end:]
        if not isinstance(item, dict) or item.get("Error"):
            raise ValueError("Invalid or unresolved module record")
        result.append(item)
    if sum(record.get("Main") is True for record in result) != 1:
        raise ValueError("Missing or ambiguous main module")
    paths = [record["Path"] for record in result]
    if len(set(paths)) != len(paths):
        raise ValueError("Duplicate module path")
    dependencies = [record for record in result if record.get("Main") is not True]
    if not dependencies or any(not record.get("Version") for record in dependencies):
        raise ValueError("Missing dependency versions")
    return dependencies


def report(directory):
    summary = {}
    graph = {}
    for name in LOCKS:
        records = modules((directory / f"{name}.json").read_text(encoding="utf-8"))
        changes = []
        for record in records:
            graph.setdefault((record["Path"], record["Version"]), set()).add(name)
            update = record.get("Update", {})
            if update and not update.get("Version"):
                raise ValueError("Invalid update record")
            if update or record.get("Retracted") or record.get("Deprecated"):
                changes.append({"module": record["Path"], "current": record["Version"],
                                "available": update.get("Version"),
                                "retracted": bool(record.get("Retracted")),
                                "deprecated": bool(record.get("Deprecated"))})
        summary[name] = {"modules": len(records), "review": changes}
    return summary, graph


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("directory", type=Path)
    args = parser.parse_args()
    try:
        summary, graph = report(args.directory)
        advisories = check_osv(graph)
        (args.directory / "graph-osv.json").write_text(json.dumps(advisories, indent=2) + "\n")
        (args.directory / "summary.json").write_text(json.dumps(summary, indent=2) + "\n")
        affected = len({(item["module"], item["version"]) for item in advisories["findings"]})
        lines = ["# External Go lock inventory", "", "Updates are compatibility-review candidates, not vulnerability findings.", "",
                 f"OSV checked {advisories['moduleVersions']} distinct module versions in the resolved graphs; {affected} have advisory records.",
                 "Graph advisories need review but are not evidence of linked or shipped vulnerable code. The required runtime/toolchain checks query actual binary inventories separately.", "",
                 "| Snapshot | Modules | Updates/retractions/deprecations to review |", "| --- | ---: | ---: |"]
        lines.extend(f"| {name} | {value['modules']} | {len(value['review'])} |" for name, value in summary.items())
        (args.directory / "summary.md").write_text("\n".join(lines) + "\n")
        print("\n".join(lines))
    except (OSError, ValueError, KeyError, TypeError, AttributeError) as error:
        parser.exit(1, f"Go inventory rejected: {error}\n")


if __name__ == "__main__":
    main()
