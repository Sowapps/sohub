#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Check traceability and report test execution separately from field acceptance."""
from pathlib import Path
import argparse
import json
import re
import subprocess
import sys
sys.path.insert(0, str(Path(__file__).resolve().parent))
import review

ROOT = Path(__file__).resolve().parents[2]
REGISTERS = ('v1', 'v2', 'refinements')
FIELD = {'android', 'provider', 'relay'}
SUITES = {'archive', 'endurance', 'codex', 'claude', 'outage', 'terminal', 'restore'}


def index(root):
    docs = root / 'docs/governance'
    ids = {}
    for group in REGISTERS:
        previous = len(ids)
        for line in (docs / (group + '.md')).read_text().splitlines():
            if not line.startswith('- ' if group == 'refinements' else '- ['):
                continue
            match = re.fullmatch(r'- (?:\[[x ]\] )?`([a-z]+(?:\.[a-z]+)+)` .+', line)
            if not match or match[1] in ids:
                raise ValueError(f'Invalid or repeated {group} ID in {line[:64]}')
            ids[match[1]] = group
        if previous == len(ids):
            raise ValueError(f'Empty register {group}')
    result = {}
    for line in (docs / 'acceptance.md').read_text().splitlines():
        if not line.startswith('|') or line.startswith(('| ---', '| ID |')):
            continue
        parts = [s.strip() for s in line.strip('|').split('|')]
        if len(parts) != 5 or not all(parts):
            raise ValueError('Missing acceptance field')
        key, scenario, expected, test, evidence = parts
        if key in result or key not in ids or scenario == expected or min(len(scenario), len(expected)) < 12:
            raise ValueError('Invalid or repeated case ' + key)
        paths = []
        for name in test.split():
            path = root / ('' if name.startswith('scripts/') else 'tests') / name
            if not path.is_file() or not path.resolve().is_relative_to((root / ('scripts' if name.startswith('scripts/') else 'tests')).resolve()):
                raise ValueError('Missing test for ' + key)
            paths.append(str(path.relative_to(root)))
        labels = set(evidence.split())
        if not labels & SUITES or labels - SUITES - FIELD:
            raise ValueError('Invalid evidence for ' + key)
        result[key] = dict(group=ids[key], tests=paths, scenario=scenario, criterion=expected, required=sorted(labels))
    if ids.keys() != result.keys():
        raise ValueError('Missing cases ' + ', '.join(sorted(ids.keys() - result.keys())))
    return result


def evaluate(rows, runs):
    for row in rows.values():
        suites = set(row['required']) - FIELD
        row['open'] = sorted(label for label in row['required']
                             if label in FIELD or not runs.get(label) or runs[label][-1][1] != 0)
        row['executed'] = not (set(row['open']) & suites)
    return {k for k, v in rows.items() if not v['executed']}


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--evidence', action='store_true', help='Require current, complete test runs and write a private report.')
    args = parser.parse_args()
    rows = index(ROOT)
    print('Acceptance cases', len(rows), *(f'{name}={sum(v["group"] == name for v in rows.values())}' for name in REGISTERS))
    if not args.evidence:
        return
    def git(*args):
        return subprocess.check_output(['git', *args], cwd=ROOT, text=True).strip()
    if git('status', '--porcelain'):
        raise ValueError('Use the clean tested checkout')
    head = git('rev-parse', 'HEAD')
    folder = ROOT / 'local/checks'
    runs = review.outcomes(folder, head)
    incomplete = evaluate(rows, runs)
    folder.mkdir(exist_ok=True, parents=True)
    (folder / (head + '.json')).write_text(json.dumps(dict(revision=head, runs=runs, cases=rows), indent=2)+'\n')
    print('Incomplete suite coverage', len(incomplete), 'Field checks outstanding', sum(bool(FIELD.intersection(r['required'])) for r in rows.values()))
    if incomplete:
        raise ValueError('Missing, failed or incomplete evidence for ' + ', '.join(sorted(incomplete)))


if __name__ == '__main__':
    try:
        main()
    except (ValueError, OSError) as exc:
        sys.exit(str(exc))
