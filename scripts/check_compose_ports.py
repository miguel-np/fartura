"""Verify the resolved Compose port policy for production and its CI override."""

import argparse
import json
import sys


def verify(model: dict, mode: str) -> None:
    services = model['services']
    web = services['web']['ports']
    if len(web) != 2 or {port['target'] for port in web} != {80, 443}:
        raise ValueError('Web must publish exactly HTTP and HTTPS.')
    for port in web:
        if port.get('protocol', 'tcp') != 'tcp':
            raise ValueError('Unexpected web port protocol.')
        if mode == 'production':
            if str(port.get('published')) != str(port['target']):
                raise ValueError('Production must keep its standard web ports.')
        elif port.get('host_ip') != '127.0.0.1' or str(port.get('published', '0')) != '0':
            raise ValueError('CI web ports must be dynamic and loopback-only.')
    for name in services.keys() - {'web'}:
        if services[name].get('ports'):
            raise ValueError(f'Unexpected published ports for {name}.')


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('mode', choices=['production', 'ci'])
    args = parser.parse_args()
    try:
        verify(json.load(sys.stdin), args.mode)
    except (ValueError, KeyError, TypeError) as error:
        print(f'Compose port policy failed: {error}', file=sys.stderr)
        return 1
    print(f'Compose port policy OK ({args.mode}).')
    return 0


if __name__ == '__main__':
    sys.exit(main())
