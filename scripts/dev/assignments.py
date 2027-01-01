#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""List isolated assignments and prepare a Codex checkout. Nothing is deleted, committed or accepted."""
import argparse
import json
import math
import os
from pathlib import Path
import re
import runpy
import stat
import subprocess as sp
import sys
import time

DEV = Path(__file__).resolve().parent
ROOT = DEV.parents[1]
CLAUDE = runpy.run_path(str(DEV/'claude.py'))
VERSION = 1
NAME = '[a-z][a-z0-9-]{0,40}'
STATES = ('preparing','prepared','working','running','review','interrupted','failed','stale','incomplete','unverified')
# No user or system Git settings, so no credential helper, template or hook is picked up.
ENV = dict(CLAUDE['ENV'],GIT_CONFIG_GLOBAL=os.devnull,GIT_CONFIG_NOSYSTEM='1')


def kind(path):
    """Type of the entry itself, never of a symlink target. None when unreadable or absent."""
    try:
        return stat.S_IFMT(os.lstat(path).st_mode)
    except OSError:
        return None


def assignments_root(root):
    directory = Path(root)/'local/assignments'
    for path in (directory.parent,directory):
        if kind(path) not in (None,stat.S_IFDIR):
            raise ValueError('Indirect assignment directory')
    return directory


def cache_size(work):
    """Bytes of regular files in the Composer cache. None when it cannot be measured."""
    if kind(work) == stat.S_IFLNK or kind(work/'vendor') == stat.S_IFLNK:
        return None
    if kind(work/'vendor') is None:
        return 0
    def fail(error):
        raise error
    total = 0
    try:
        for folder,_,files in os.walk(work/'vendor',onerror=fail,followlinks=False):
            for name in files:
                info = os.lstat(os.path.join(folder,name))
                if stat.S_ISREG(info.st_mode):
                    total += info.st_size
    except OSError:
        return None
    return total


def describe(job):
    """Only fixed words and numbers leave the record. Free text is never reported."""
    status, state = {}, 'incomplete'
    if kind(job/'status.json') == stat.S_IFREG and kind(job/'runner.json') in (None,stat.S_IFREG):
        state = CLAUDE['assignment_state'](job)
        try:
            status = json.loads((job/'status.json').read_text())
        except (OSError,ValueError):
            status = {}
        if not isinstance(status,dict):
            status = {}
    state = state if state in STATES else 'unknown'
    # The Claude runner predates the client field.
    client = status.get('client','claude') if status else 'unknown'
    seconds, denied = status.get('seconds'), status.get('denied')
    return dict(name=job.name,
                client=client if client in ('claude','codex') else 'unknown',
                state=state,
                unfinished=state != 'review',
                seconds=seconds if type(seconds) in (int,float) and math.isfinite(seconds) and seconds >= 0 else None,
                denied=denied if type(denied) is int and denied >= 0 else None,
                vendor_bytes=cache_size(job/'work'))


def listing(root=ROOT):
    directory = assignments_root(root)
    rows, skipped = [], 0
    for job in sorted(directory.iterdir()) if directory.is_dir() else []:
        found = kind(job)
        if found == stat.S_IFDIR and re.fullmatch(NAME,job.name):
            rows.append(describe(job))
        elif found in (stat.S_IFDIR,stat.S_IFLNK):
            skipped += 1
    return dict(version=VERSION,assignments=rows,skipped=skipped)


def gate():
    """The holder needs an active plan with the agents scope. Raises when refused."""
    sp.run([sys.executable,'-IB',str(DEV/'authority.py'),'agents'],check=True,capture_output=True,timeout=30)
    watch = runpy.run_path(str(DEV/'watch.py'))
    meter = watch['BUDGET']['EFFORT']
    record = meter['record_for'](ROOT)
    if 'continuity' in record['scope']:
        report = meter['collect'](ROOT,record,record['review']['started'],time.time())
        watch['check_capacity'](report, record)


def prepare(name, root=ROOT, authorize=gate):
    """Clone the committed HEAD for delegated Codex work. No client is started."""
    if not re.fullmatch(NAME,name):
        raise ValueError('Invalid assignment name')
    authorize()
    directory = assignments_root(root)
    if kind(directory/(name+'.txt')) != stat.S_IFREG:
        raise ValueError('Store the brief first')
    job = directory/name
    job.mkdir(mode=0o700)
    work = job/'work'
    report = dict(client='codex',state='preparing')
    def save():
        CLAUDE['write_atomic'](job/'status.json',json.dumps(report,indent=2)+'\n')
    def git(*args, cwd=work):
        return sp.run(['git',*args],env=ENV,cwd=cwd,check=True,capture_output=True,text=True,timeout=30).stdout.strip()
    save()
    try:
        git('clone','-q','--no-local','--single-branch',str(root),str(work),cwd=job)
        # Without a remote, the clone has no configured way back into the shared repository.
        git('remote','remove','origin')
        git('switch','-qc','job/'+name)
        if git('status','--porcelain'):
            raise ValueError('Checkout is not clean')
        report.update(state='prepared',revision=git('rev-parse','HEAD'))
    finally:
        if report['state'] != 'prepared':
            report.update(state='failed')
        save()
    return report


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__)
    actions = parser.add_subparsers(dest='action',required=True)
    actions.add_parser('list')
    actions.add_parser('prepare').add_argument('assignment')
    args = parser.parse_args(argv)
    try:
        if args.action == 'list':
            print(json.dumps(listing(),indent=2))
        else:
            report = prepare(args.assignment)
            print('prepared',args.assignment,report['revision'][:10])
    except (OSError,ValueError,sp.SubprocessError):
        # Exception texts can carry private paths.
        sys.exit('Stopped. Check authority, assignment name, brief and existing state. Nothing was deleted.')


if __name__ == '__main__':
    os.umask(0o077)
    main()
