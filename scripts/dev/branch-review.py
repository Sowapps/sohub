#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Compare a private first-review report with the actual branch and lot."""
import argparse
import json
import os
from pathlib import Path
import re
import subprocess as sp

PRINCIPLES = ('hexagonal', 'solid', 'dry', 'clean_code', 'maintainability')


def git(*args):
    return sp.check_output(['git', *args], text=True)


def unique(items):
    result = dict(items)
    if len(result) != len(items):
        raise ValueError('Duplicate report key')
    return result


def check_principles(assessments):
    """Require a traceable assessment. The holder judges its relevance."""
    if not isinstance(assessments, dict) or set(assessments) != set(PRINCIPLES):
        raise ValueError('Check coverage of principles')
    for name, assessment in assessments.items():
        if not isinstance(assessment, dict) or set(assessment) not in ({'evidence'}, {'reason'}):
            raise ValueError(f'Provide evidence or an exclusion reason for {name}')
        value = next(iter(assessment.values()))
        if not isinstance(value, str) or not value.strip():
            raise ValueError(f'Missing assessment for {name}')


def coverage(report, base, head, paths, criteria):
    if (not isinstance(report, dict) or report.get('base') != base or report.get('head') != head
            or report.get('verdict') not in ('ACCEPT','REVISE')):
        raise ValueError('Missing verdict or stale revision')
    for section, expected in [('files', paths), ('criteria', criteria)]:
        actual = report.get(section)
        if (not expected or not isinstance(actual, dict) or set(actual) != set(expected)
                or not all(isinstance(value, str) and value.strip() for value in actual.values())):
            raise ValueError('Check coverage of ' + section)
    check_principles(report.get('principles'))


def compare(report, base, head, paths, criteria):
    coverage(report, base, head, paths, criteria)
    if report['verdict'] != 'ACCEPT':
        raise ValueError('Missing acceptance')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('base')
    parser.add_argument('scope', type=Path)
    parser.add_argument('lot', type=int)
    parser.add_argument('report', type=Path)
    args = parser.parse_args()
    groups = json.loads(args.scope.read_bytes(), object_pairs_hook=unique)['criteria']
    if (not isinstance(groups, list) or not 1 <= args.lot <= len(groups)
            or not isinstance(groups[args.lot - 1], dict)):
        raise ValueError('Invalid lot')
    if not re.fullmatch('[a-f0-9]{40}', args.base) or git('status', '--porcelain'):
        raise ValueError('Expected full base commit and clean checkout')
    head = git('rev-parse', 'HEAD').strip()
    git('merge-base', '--is-ancestor', args.base, head)
    raw = sp.check_output(['git', 'diff', '--name-only', '--no-renames', '-z', args.base, head])
    paths = [os.fsdecode(path) for path in raw.split(b'\0')[:-1]]
    compare(json.loads(args.report.read_bytes(), object_pairs_hook=unique),
            args.base, head, paths, groups[args.lot - 1])
    print(f'Coverage matched for lot {args.lot}, {len(paths)} paths at {head[:10]}')


if __name__ == '__main__':
    try:
        main()
    except (OSError, KeyError, TypeError, ValueError, sp.CalledProcessError) as error:
        raise SystemExit(f'Coverage not established. {error}') from None
