# @author Florent HAZARD <f.hazard@sowapps.com>
"""Compare two private first reviews against the same adjudicated defects."""
import argparse
import json
from pathlib import Path
import re
import runpy
import sys

branch = runpy.run_path(str(Path(__file__).with_name('branch-review.py')))
FIELDS = ('calls', 'fresh', 'cached', 'output')


def score(sample, reference):
    costs = sample['cost']
    if (sample['gaps'] != [] or any(type(costs[k]) != int or costs[k] < 0 for k in FIELDS)
            or not costs['calls']):
        raise ValueError('Incomplete counters')
    findings = sample['report']['findings']
    decisions = sample['decisions']
    if (not isinstance(findings, list) or not isinstance(decisions, list)
            or len(findings) != len(decisions)
            or any(not isinstance(f, str) or not f.strip() for f in findings)):
        raise ValueError('Adjudicate each finding')
    found = set()
    false = 0
    for decision in decisions:
        if decision == 'false_positive':
            false += 1
        elif decision != 'observation':
            if decision not in reference:
                raise ValueError('Unknown defect')
            found.add(decision)
    return dict(cost={k:costs[k] for k in FIELDS}, detected=len(found),
                missed=len(reference-found), false_positives=false)


def compare(data, paths, criteria):
    defects = data['defects']
    if (not isinstance(defects, list) or len(set(defects)) != len(defects)
            or any(not isinstance(d,str) or not d.strip() or d in ('observation','false_positive')
                   for d in defects)):
        raise ValueError('Invalid reference set')
    results = {}
    for key in ('baseline', 'candidate'):
        sample = data[key]
        branch['coverage'](sample['report'], data['base'], data['head'], paths, criteria)
        results[key] = score(sample, set(defects))
    return results


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('pair',type=Path)
    parser.add_argument('scope',type=Path)
    parser.add_argument('lot',type=int)
    args = parser.parse_args()
    def read(path):
        return json.loads(path.read_bytes(), object_pairs_hook=branch['unique'])
    data = read(args.pair)
    groups = read(args.scope)['criteria']
    if not 1 <= args.lot <= len(groups):
        raise ValueError()
    git = branch['git']
    for key in ('base','head'):
        if not re.fullmatch('[a-f0-9]{40}',data[key]):
            raise ValueError()
        if git('rev-parse','--verify',data[key]+'^{commit}').strip() != data[key]:
            raise ValueError()
    paths = git('diff','--no-renames','--name-only','-z',data['base'],data['head']).split('\0')[:-1]
    print(json.dumps(compare(data,paths,groups[args.lot-1])))


if __name__ == '__main__':
    try:
        main()
    except (ValueError, KeyError, TypeError, OSError):
        sys.exit('Check both revisions, review coverage, counters and adjudication.')
