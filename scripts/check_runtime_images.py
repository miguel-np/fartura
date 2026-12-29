#!/usr/bin/env python3
"""Reject an effective Compose configuration that can launch unapproved images."""

import argparse
import json
from pathlib import Path


def verify(config, app, caddy, postgres, redis, aws):
    expected = {
        "app": app, "worker": app, "web": caddy, "database": postgres,
        "redis": redis, "backup-cli": aws,
    }
    services = config.get("services", {})
    if not isinstance(services, dict) or set(services) != set(expected):
        raise ValueError("unexpected set of runtime services")
    for service, image in expected.items():
        settings = services[service]
        if settings.get("image") != image or settings.get("pull_policy") != "never":
            raise ValueError(f"unapproved image or pull policy: {service}")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("config", type=Path)
    for name in ("app", "caddy", "postgres", "redis", "aws"):
        parser.add_argument(name)
    args = parser.parse_args()
    try:
        verify(json.loads(args.config.read_text()), args.app, args.caddy, args.postgres, args.redis, args.aws)
    except (OSError, ValueError, TypeError, AttributeError) as error:
        parser.exit(1, f"Runtime image policy rejected: {error}\n")


if __name__ == "__main__":
    main()
