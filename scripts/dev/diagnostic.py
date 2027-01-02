# @author Florent HAZARD <f.hazard@sowapps.com>
"""Read bounded committed excerpts or wait for one specific checks.sh result."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import re
import subprocess as sp
import sys
import time

ROOT = Path(__file__).resolve().parents[2]
RUN = re.compile(r'([a-f0-9]{10})-([a-z0-9-]+)-[a-zA-Z0-9]{8}')


def git(root, *args):
    return sp.check_output(['git', *args], cwd=root, stderr=sp.DEVNULL)


def excerpts(root, revision, spans, limit, after):
    """Use one immutable revision, one read per file and one limit for the batch."""
    if not 1 <= len(spans) <= 16 or not 256 <= limit <= 16384:
        raise ValueError()
    files, body = {}, []
    size = 0
    for span in dict.fromkeys(spans):
        match = re.fullmatch(r'((?:scripts|src|tests|docs|web|notes)/[\w./-]+):(\d+)-(\d+)',span)
        if not match or '..' in match[1].split('/'):
            raise ValueError()
        name, first, last = match[1], int(match[2]), int(match[3])
        if name not in files:
            obj = revision+':'+name
            if int(git(root,'cat-file','-s',obj)) > 2**20:
                raise ValueError()
            data = git(root,'cat-file','blob',obj)
            if b'\0' in data:
                raise ValueError()
            files[name] = data.decode().splitlines()
        if not 1 <= first <= last <= len(files[name]):
            raise ValueError()
        block = span+'\n'+'\n'.join(files[name][first-1:last])+'\n'
        size += len(block.encode())
        if size > limit:
            raise ValueError('Narrow the requested lines')
        body.append(block)
    text = ''.join(body)
    digest = hashlib.sha256(text.encode()).hexdigest()
    header = revision+' '+digest
    return header+' unchanged' if after == digest else header+'\n'+text


def status(folder, revision, name):
    """Only parse runner markers. Application output stays in the original log."""
    match = RUN.fullmatch(name)
    if not match or not revision.startswith(match[1]):
        raise ValueError()
    path = folder/(name+'.log')
    if path.resolve()!=path or not path.is_file() or path.stat().st_uid!=os.getuid():
        raise ValueError()
    group = match[2]
    with path.open('rb') as stream:
        first = stream.readline(160)
        if not first or not first.endswith(b'\n'):
            return dict(state='pending')
        if first != f'Start {revision} {group}\n'.encode():
            raise ValueError()
        stream.seek(max(0,os.fstat(stream.fileno()).st_size-256))
        last = stream.read().split(b'\n')
    if len(last) < 3 or last[-3] != f'Complete {name}'.encode():
        return dict(state='pending')
    end = re.fullmatch(rb'End '+group.encode()+rb' (\d+)s exit (\d+)',last[-2])
    if end and not last[-1]:
        return dict(state='failed' if int(end[2]) else 'finished',seconds=int(end[1]),code=int(end[2]))
    return dict(state='pending')


def wait(read, seconds, clock=time.monotonic, sleep=time.sleep):
    if not 0 <= seconds <= 1200:
        raise ValueError()
    deadline = clock()+seconds
    while True:
        result = read()
        if result['state'] != 'pending':
            return result
        remaining = deadline-clock()
        if remaining <= 0:
            return dict(state='timeout' if seconds else 'pending')
        sleep(min(1,remaining))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    modes = parser.add_subparsers(dest='mode',required=True)
    view = modes.add_parser('read')
    view.add_argument('spans',nargs='+')
    view.add_argument('--limit',type=int,default=4096)
    view.add_argument('--after')
    check = modes.add_parser('wait')
    check.add_argument('run')
    check.add_argument('--seconds',type=int,default=60)
    args = parser.parse_args()
    head = git(ROOT,'rev-parse','HEAD').decode().strip()
    if args.mode == 'read':
        print(excerpts(ROOT,head,args.spans,args.limit,args.after))
        return 0
    result = wait(lambda:status(ROOT/'local/checks',head,args.run),args.seconds)
    if git(ROOT,'rev-parse','HEAD').decode().strip()!=head:
        raise ValueError()
    print(json.dumps(dict(run=args.run,**result)))
    return {'finished':0,'failed':1,'pending':2,'timeout':3}[result['state']]


if __name__ == '__main__':
    try:
        sys.exit(main())
    except (ValueError, OSError, sp.SubprocessError):
        sys.exit('Check revision, run identity and log, or narrow the committed line range.')
