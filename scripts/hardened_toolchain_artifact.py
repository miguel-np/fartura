#!/usr/bin/env python3
"""Transfer verified native tool binaries within one exact workflow attempt."""

import argparse
from contextlib import contextmanager
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import stat

TOOLS = ("actionlint", "gitleaks", "docker-compose", "trivy", "k6")
MACHINE = {"amd64": 62, "arm64": 183}
MAX_BINARY_BYTES = 250 * 1024 * 1024
MAX_MANIFEST_BYTES = 16 * 1024


def context(commit, run_id, attempt, architecture):
    if not re.fullmatch(r"[a-f0-9]{40}", commit):
        raise ValueError("invalid workflow commit")
    if not all(re.fullmatch(r"[1-9][0-9]*", value) for value in (run_id, attempt)):
        raise ValueError("invalid workflow run or attempt")
    if architecture not in MACHINE:
        raise ValueError("invalid native architecture")
    return {"commit": commit, "run_id": run_id, "attempt": attempt, "architecture": architecture}


@contextmanager
def read_regular(path, maximum):
    descriptor = os.open(path, os.O_RDONLY | os.O_NOFOLLOW)
    try:
        info = os.fstat(descriptor)
        if not stat.S_ISREG(info.st_mode) or not 0 < info.st_size <= maximum:
            raise ValueError(f"{path.name}: invalid file type or size")
        with os.fdopen(descriptor, "rb") as stream:
            descriptor = -1
            yield stream
    finally:
        if descriptor != -1:
            os.close(descriptor)


def read_small(path):
    with read_regular(path, MAX_MANIFEST_BYTES) as stream:
        data = stream.read(MAX_MANIFEST_BYTES + 1)
        if len(data) > MAX_MANIFEST_BYTES:
            raise ValueError("manifest exceeds size limit")
        return data


def pinned_digests(path):
    lines = read_small(path).decode("ascii").splitlines()
    result = {}
    for line in lines:
        match = re.fullmatch(r"([a-f0-9]{64})  (actionlint|gitleaks|docker-compose|trivy|k6)", line)
        if not match or match[2] in result:
            raise ValueError("invalid or duplicate expected digest")
        result[match[2]] = match[1]
    if set(result) != set(TOOLS):
        raise ValueError("missing expected tool digest")
    return result


def require_directory(path):
    if path.is_symlink() or not path.is_dir():
        raise ValueError("expected a real tool directory")


def validate_binary(source, expected, architecture, destination=None):
    digest = hashlib.sha256()
    with read_regular(source, MAX_BINARY_BYTES) as stream:
        header = stream.read(20)
        if (len(header) != 20 or header[:7] != b"\x7fELF\x02\x01\x01"
                or int.from_bytes(header[18:20], "little") != MACHINE[architecture]):
            raise ValueError(f"{source.name}: incorrect native architecture")
        stream.seek(0)
        if destination is None:
            output = None
        else:
            output = destination.open("xb")
        try:
            total = 0
            while block := stream.read(1024 * 1024):
                total += len(block)
                if total > MAX_BINARY_BYTES:
                    raise ValueError("binary exceeds size limit")
                digest.update(block)
                if output is not None:
                    output.write(block)
        finally:
            if output is not None:
                output.close()
    if digest.hexdigest() != expected:
        raise ValueError(f"{source.name}: binary digest mismatch")
    if destination is not None:
        destination.chmod(0o700)


def verify_tool(directory, expected, architecture, name):
    if name not in TOOLS:
        raise ValueError("unexpected tool name")
    require_directory(directory)
    validate_binary(directory / name, expected[name], architecture)


def verify(directory, expected, architecture):
    for name in TOOLS:
        verify_tool(directory, expected, architecture, name)


def transfer(source, destination, expected, workflow, pack):
    require_directory(source)
    if destination.exists() or destination.is_symlink():
        raise ValueError("destination must not already exist")
    manifest = {"schema": 1, **workflow, "sha256": expected}
    if not pack:
        if set(item.name for item in source.iterdir()) != set(TOOLS) | {"manifest.json"}:
            raise ValueError("unexpected toolchain artifact members")
        observed = json.loads(read_small(source / "manifest.json"))
        if observed != manifest:
            raise ValueError("artifact manifest does not match this workflow attempt or pinned toolchain")
    # Exclusive directory creation refuses an existing path; only a directory
    # created by this invocation is removed on failure. Callers must wait for
    # successful return before executing any output.
    destination.mkdir(mode=0o700, exist_ok=False)
    try:
        for name in TOOLS:
            validate_binary(source / name, expected[name], workflow["architecture"], destination / name)
        (destination / "manifest.json").write_text(json.dumps(manifest, sort_keys=True) + "\n")
    except BaseException:
        shutil.rmtree(destination)
        raise


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("command", choices=("verify", "verify-tool", "pack", "unpack"))
    parser.add_argument("source", type=Path)
    parser.add_argument("pinned", type=Path)
    parser.add_argument("architecture", choices=MACHINE)
    parser.add_argument("--destination", type=Path)
    parser.add_argument("--tool", choices=TOOLS)
    parser.add_argument("--commit")
    parser.add_argument("--run-id")
    parser.add_argument("--attempt")
    args = parser.parse_args()
    try:
        expected = pinned_digests(args.pinned)
        if args.command == "verify":
            verify(args.source, expected, args.architecture)
        elif args.command == "verify-tool":
            if args.tool is None:
                raise ValueError("a named tool is required")
            verify_tool(args.source, expected, args.architecture, args.tool)
        else:
            if not all((args.destination, args.commit, args.run_id, args.attempt)):
                raise ValueError("workflow context and destination are required")
            workflow = context(args.commit, args.run_id, args.attempt, args.architecture)
            transfer(args.source, args.destination, expected, workflow, args.command == "pack")
    except (OSError, ValueError, UnicodeError, TypeError) as error:
        parser.exit(1, f"Toolchain transfer rejected: {error}\n")
    print("Verified native toolchain.")


if __name__ == "__main__":
    main()
