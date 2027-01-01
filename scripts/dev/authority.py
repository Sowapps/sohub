#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Check the supervisor's private approval record. No command grants approval."""
import json
import runpy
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


STANDING = ('extend', 'backup')


def standing(directory, action):
    """A dated operator instruction that stays valid between plans, for bounded actions only."""
    path = directory / 'standing.json'
    if action not in STANDING or path.is_symlink() or not path.is_file() or path.stat().st_mode & 0o077:
        return False
    evidence = json.loads(path.read_text()).get(action)
    return isinstance(evidence,str) and bool(evidence.strip())


def check_tag(record, name, commit):
    # The approved plan names each tag with its full commit, which may be older than HEAD.
    tags = record.get('tags')
    if not isinstance(tags,dict) or not re.fullmatch('[a-f0-9]{40}',commit) or tags.get(name) != commit:
        raise ValueError('Tag absent from the approved plan.')


def check_client_version(source, expected):
    # The page and the wake probe share this constant. Agreement between
    # those two alone cannot detect an old version left in the next build.
    values = re.findall(r"^\s*private const string VERSION = '([^']+)';",source,re.M)
    if values != [expected]:
        raise ValueError('Web version differs from the approved delivery.')


def main():
    directory = ROOT/'local/supervisor'
    args = sys.argv[1:]
    adp = runpy.run_path(str(ROOT/'scripts/dev/adp.py'))
    if args[:1] == ['--hook']:
        # A managed Git checkout stays managed after a lost private directory.
        if not directory.exists() and not directory.is_symlink():
            try:
                if adp['home']() is None:
                    return
            except (OSError,ValueError,sp.SubprocessError):
                sys.exit('Cannot verify supervision root.')
        args = args[1:]
    if len(args)!=1 and not (len(args)==3 and args[0]=='tag'):
        sys.exit('Specify an authorized action.')
    git = ['git','-C',str(ROOT)]
    try:
        revision = sp.check_output([*git,'rev-parse','HEAD'],text=True).strip()
        if directory.resolve() != directory:
            raise ValueError()
        if len(args)==1 and standing(directory,args[0]):
            adp['caller'](directory,adp['holder'](directory))
            print('Standing instruction',args[0])
            return
        # Check the original publication scope, then evaluate the final ledger phase without reopening delivery.
        permission = {'version':'verify', 'commit':'verify', 'close':'publish', 'suspend':'publish'}.get(args[0], args[0])
        record = check(directory,permission,revision)
        adp['require_owner'](record, native=args[0] not in ('verify','version'))
        if 'edit' in record['scope'] and args[0] in ('publish','deploy','close','suspend'):
            memory = runpy.run_path(str(ROOT/'scripts/dev/memory.py'))
            memory['check'](ROOT, adp['home'](), record, revision)
            evidence = runpy.run_path(str(ROOT/'scripts/dev/evidence.py'))
            evidence['release_checks'](ROOT, adp['home'](), record, revision, args[0])
            evidence['assess'](adp['home'](), record, revision, args[0], quiet=True)
        if len(args)==3:
            check_tag(record,*args[1:])
        if args[0] in ('publish','deploy','close','suspend','version'):
            source = sp.check_output([*git,'show',revision+':src/Http/Web.php'],text=True)
            check_client_version(source,record['version'])
        sp.run([*git,'merge-base','--is-ancestor',record['base'],revision],check=True)
    except (OSError,ValueError,TypeError,KeyError,sp.CalledProcessError):
        sys.exit('Stopped. Check the approved plan, action, independent review and verified revision.')
    print(record['plan'],record['version'],args[0],revision[:10])


if __name__ == '__main__':
    main()
