#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Check the supervisor's private approval record. No command grants approval."""
import json
from pathlib import Path
import re
import subprocess as sp
import sys

ROOT = Path(__file__).resolve().parents[2]


def check(directory, action, revision):
    path = directory / 'active.json'
    if path.is_symlink() or not path.is_file() or path.stat().st_mode & 0o077:
        raise ValueError()
    record = json.loads(path.read_text())
    scope = record['scope']
    if (record['approval'] != 'GO' or not record['plan'] or not record['evidence']
            or not isinstance(scope,list) or action not in scope
            or not re.fullmatch(r'v\d+\.\d+\.\d+(-r\d+)?', record['version'])
            or not re.fullmatch('[a-f0-9]{40}',record['base'])):
        raise ValueError()
    if action in ('publish','deploy'):
        review = record.get('review', {})
        if not isinstance(review,dict) or record.get('verified') != revision or review.get('revision') != revision:
            raise ValueError()
        for field in ('alternative','observation','independent','counterexample'):
            if not isinstance(review.get(field),str) or not review[field].strip():
                raise ValueError()
    return record


def check_client_version(source, expected):
    # The page and the wake probe share this constant. Agreement between
    # those two alone cannot detect an old version left in the next build.
    values = re.findall(r"^\s*private const string VERSION = '([^']+)';",source,re.M)
    if values != [expected]:
        raise ValueError('Web version differs from the approved delivery.')


def main():
    directory = ROOT/'local/supervisor'
    args = sys.argv[1:]
    if args[:1] == ['--hook']:
        if not directory.exists():
            return
        args = args[1:]
    if len(args)!=1:
        sys.exit('Specify an authorized action.')
    git = ['git','-C',str(ROOT)]
    try:
        revision = sp.check_output([*git,'rev-parse','HEAD'],text=True).strip()
        record = check(directory,'verify' if args[0]=='version' else args[0],revision)
        if args[0] in ('publish','deploy','version'):
            source = sp.check_output([*git,'show',revision+':src/Http/Web.php'],text=True)
            check_client_version(source,record['version'])
        sp.run([*git,'merge-base','--is-ancestor',record['base'],revision],check=True)
    except (OSError,ValueError,TypeError,KeyError,sp.CalledProcessError):
        sys.exit('Stopped. Check the approved plan, action, independent review and verified revision.')
    print(record['plan'],record['version'],args[0],revision[:10])


if __name__ == '__main__':
    main()
