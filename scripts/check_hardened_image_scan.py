#!/usr/bin/env python3
"""Fail closed if a hardened runtime image scan is incomplete or vulnerable."""

import argparse
import json
from pathlib import Path


EXPECTED_OS = {"app": "alpine", "caddy": "alpine", "postgres": "alpine", "redis": "alpine", "aws": "amazon", "load-storage": "alpine"}
EXPECTED_BINARY = {
    "caddy": ("usr/bin/caddy", {
        "github.com/caddyserver/caddy/v2": "v2.11.9",
        "github.com/go-jose/go-jose/v4": "v4.1.9",
        "go.opentelemetry.io/otel/exporters/otlp/otlplog/otlploggrpc": "v0.24.0",
        "go.opentelemetry.io/otel/exporters/otlp/otlplog/otlploghttp": "v0.24.0",
        "go.opentelemetry.io/otel/exporters/otlp/otlpmetric/otlpmetricgrpc": "v1.48.0",
        "go.opentelemetry.io/otel/exporters/otlp/otlpmetric/otlpmetrichttp": "v1.48.0",
        "go.opentelemetry.io/otel/exporters/otlp/otlptrace": "v1.48.0",
        "go.opentelemetry.io/otel/exporters/otlp/otlptrace/otlptracegrpc": "v1.48.0",
        "go.opentelemetry.io/otel/exporters/otlp/otlptrace/otlptracehttp": "v1.48.0",
        "stdlib": "v1.27.5",
    }),
    "postgres": ("usr/local/bin/gosu", {
        "github.com/tianon/gosu": "v0.0.0-20261025094355-29b939aa5bd4",
        "golang.org/x/sys": "v0.51.0",
        "stdlib": "v1.27.5",
    }),
}


def verify(report, service, image_id, architecture):
    if report.get("SchemaVersion") != 2 or report.get("Trivy", {}).get("Version") != "0.77.0":
        raise ValueError("unexpected scanner report version")
    if report.get("ArtifactType") != "container_image":
        raise ValueError("scan is not a container image report")
    metadata = report.get("Metadata", {})
    if metadata.get("ImageID") != image_id:
        raise ValueError("scan is not for the inspected local image")
    config = metadata.get("ImageConfig", {})
    if config.get("architecture") != architecture or config.get("os") != "linux":
        raise ValueError("wrong image platform")
    if metadata.get("OS", {}).get("Family") != EXPECTED_OS[service]:
        raise ValueError("missing or unexpected operating system")
    results = report.get("Results")
    if not isinstance(results, list) or not any(
        item.get("Class") == "os-pkgs" and item.get("Packages") for item in results
    ):
        raise ValueError("OS package inventory missing")
    if service == "app" and not any(
        item.get("Type") == "composer-vendor" and item.get("Packages") for item in results
    ):
        raise ValueError("Composer runtime package inventory missing")
    if service == "load-storage" and not any(
        item.get("Type") == "python-pkg"
        and any(package.get("Name", "").lower() == "moto" and package.get("Version") == "5.1.18"
                for package in item.get("Packages", []))
        for item in results
    ):
        raise ValueError("Moto Python package inventory missing or unexpected version")
    if service in EXPECTED_BINARY:
        target, expected = EXPECTED_BINARY[service]
        binaries = [item for item in results if item.get("Type") == "gobinary" and item.get("Target") == target]
        if len(binaries) != 1:
            raise ValueError(f"missing or ambiguous binary scan: {target}")
        packages = {item.get("Name"): item.get("Version") for item in binaries[0].get("Packages", [])}
        for name, version in expected.items():
            installed = packages.get(name, "")
            if installed not in (version, version + "+dirty"):
                raise ValueError(f"unexpected binary component: {name} {installed}")
        if service == "caddy" and "github.com/go-jose/go-jose/v3" in packages:
            raise ValueError("unsupported go-jose v3 is still present")
    total = sum(len(item.get("Vulnerabilities") or []) for item in results)
    if total:
        raise ValueError(f"{total} vulnerability records; every severity is blocking")
    return sum(len(item.get("Packages") or []) for item in results)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("report", type=Path)
    parser.add_argument("service", choices=EXPECTED_OS)
    parser.add_argument("image_id")
    parser.add_argument("architecture", choices=("amd64", "arm64"))
    args = parser.parse_args()
    try:
        count = verify(json.loads(args.report.read_text()), args.service, args.image_id, args.architecture)
    except (OSError, ValueError, TypeError, KeyError, AttributeError) as error:
        parser.exit(1, f"Hardened image scan rejected: {error}\n")
    print(f"Hardened {args.service} ({args.architecture}): {count} package records, zero vulnerabilities.")


if __name__ == "__main__":
    main()
