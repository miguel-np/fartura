#!/usr/bin/env python3
"""Fail closed unless the exact protected-main commit has a green CI result."""

import argparse
import json
from pathlib import Path
import re

REQUIRED_JOBS = {
    "Repository checks", "PHP quality and database tests", "Browser tests",
    "Production image and smoke test", "quality",
    "Hardened service images (amd64)", "Hardened service images (arm64)",
    "Hardened CI toolchain (amd64)", "Hardened CI toolchain (arm64)",
}
MAIN_EVENTS = {"push", "schedule", "workflow_dispatch"}


def approved_run(data, commit):
    if not re.fullmatch(r"[a-f0-9]{40}", commit):
        raise ValueError("Invalid commit SHA.")
    runs = data["workflow_runs"]
    if not isinstance(runs, list) or not runs or data["total_count"] != len(runs):
        raise ValueError("Missing or incomplete CI run list.")
    matches = [run for run in runs if run.get("head_sha") == commit
               and run.get("head_branch") == "main" and run.get("event") in MAIN_EVENTS
               and run.get("path") == ".github/workflows/ci.yml"]
    if not matches or not any(run["event"] == "push" and run.get("conclusion") == "success" for run in matches):
        raise ValueError("No successful post-merge CI execution for this commit.")
    latest = max(matches, key=lambda run: run["id"])
    if latest.get("status") != "completed" or latest.get("conclusion") != "success":
        raise ValueError("The latest main CI execution is not green.")
    if not all(type(latest.get(k)) is int and latest[k] > 0 for k in ("id", "run_attempt")):
        raise ValueError("Invalid workflow run identity.")
    return latest["id"], latest["run_attempt"]


def approved_jobs(data, run_id, attempt, commit):
    jobs = data["jobs"]
    if not isinstance(jobs, list) or data["total_count"] != len(jobs):
        raise ValueError("Incomplete CI job list.")
    names = [job["name"] for job in jobs]
    if len(names) != len(REQUIRED_JOBS) or set(names) != REQUIRED_JOBS:
        raise ValueError("Unexpected or missing CI checks.")
    if any(job.get("run_id") != run_id or job.get("run_attempt") != attempt
           or job.get("head_sha") != commit or job.get("status") != "completed"
           or job.get("conclusion") != "success" for job in jobs):
        raise ValueError("A required check did not succeed on the exact CI attempt.")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("command", choices=("run", "jobs"))
    parser.add_argument("report", type=Path)
    parser.add_argument("commit")
    parser.add_argument("--run-id", type=int)
    parser.add_argument("--attempt", type=int)
    args = parser.parse_args()
    try:
        data = json.loads(args.report.read_text(encoding="utf-8"))
        if args.command == "run":
            run_id, attempt = approved_run(data, args.commit)
            print(run_id, attempt)
        else:
            if not args.run_id or not args.attempt:
                raise ValueError("Missing CI run identity.")
            approved_jobs(data, args.run_id, args.attempt, args.commit)
            print("Exact required CI checks verified.")
    except (OSError, ValueError, KeyError, TypeError, AttributeError) as error:
        parser.exit(1, f"Release CI rejected: {error}\n")


if __name__ == "__main__":
    main()
