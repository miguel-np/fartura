"""Enforce the measured PHP line-coverage floor from a PHPUnit Clover report."""

import argparse
import sys
import xml.etree.ElementTree as ET
from pathlib import Path


# Measured on 300c00b (CI 52617031372): 4,905 / 5,749 executable lines = 85.32%.
# Preserve the verified 85% target; compare the exact ratio, not the rounded display.
MIN_PER_MILLE = 850


def verify(report: Path) -> tuple[int, int]:
    root = ET.parse(report).getroot()
    if root.tag != 'coverage':
        raise ValueError('Expected a Clover coverage document.')
    metrics = root.findall('./project/metrics')
    if len(metrics) != 1:
        raise ValueError('Expected exactly one project-level metrics record.')
    total = int(metrics[0].attrib['statements'])
    covered = int(metrics[0].attrib['coveredstatements'])
    if total <= 0 or covered < 0 or covered > total:
        raise ValueError('Invalid or empty line coverage metrics.')
    if covered * 1000 < total * MIN_PER_MILLE:
        raise ValueError(f'Line coverage {100 * covered / total:.2f}% is below {MIN_PER_MILLE / 10:.1f}%.')
    return covered, total


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('report', type=Path)
    args = parser.parse_args()
    try:
        covered, total = verify(args.report)
    except (OSError, ET.ParseError, KeyError, ValueError) as error:
        print(f'Coverage gate failed: {error}', file=sys.stderr)
        return 1
    print(f'PHP line coverage: {covered}/{total} ({100 * covered / total:.2f}%), minimum {MIN_PER_MILLE / 10:.1f}%.')
    return 0


if __name__ == '__main__':
    sys.exit(main())
