# @author Florent HAZARD <f.hazard@sowapps.com>
"""An independent observer for a single approved session. Never send input or restart a client."""
import fcntl
import json
import os
from pathlib import Path
import runpy
import select
import subprocess as sp
import sys
import time

DEV = Path(__file__).resolve().parent
POLICY = runpy.run_path(str(DEV/'adp.py'))
BUDGET = runpy.run_path(str(DEV/'budget.py'))
STALE = 20*60


def check_capacity(report, record):
    if report['gaps'] or BUDGET['crossed'](report['total'], BUDGET['settings'](record)):
        raise ValueError('Reserve remaining capacity for completion and review')


def progress(directory, record):
    stamps = [record['review']['started']]
    for suffix in ('events.jsonl','pulse'):
        path = directory/(record['plan']+'.'+suffix)
        if path.is_file() and not path.is_symlink():
            stamps.append(path.stat().st_mtime)
    return max(stamps)


def observe(directory, record, alive, now):
    active = directory/'active.json'
    if not active.exists():
        return 'closed'
    current = json.loads(POLICY['private'](active))
    if any(record[k]!=current[k] for k in ('plan','holder','baseline')):
        return 'closed'
    if not alive:
        return 'exited'
    return 'stalled' if now-progress(directory,record)>=STALE else 'running'


def alert(directory, record, reason):
    # A dead parent no longer has authority to publish. Keep the durable local alarm.
    path = directory/(record['plan']+'.alarm')
    try:
        with path.open('x') as out:
            print(reason, int(time.time()),file=out)
    except FileExistsError:
        return
    print('ALERT',reason,'Review the current holder and run memory.py resume.',flush=True)
    if reason != 'stalled':
        return
    current = json.loads(POLICY['private'](directory/'active.json'))
    contact = record['review']['budget'].get('contact')
    if (not contact or current['review']['budget'].get('contact') != contact
            or any(current[k] != record[k] for k in ('plan','baseline','holder','scope','approval'))):
        return
    record = current
    root = directory.parents[1]
    bridge = runpy.run_path(str(root/'scripts/dev/sohub-mcp.py'))
    call = bridge['call']
    BUDGET['authorize'](root,record)
    contact = record['review']['budget']['contact']
    if not automatic_route(root,call,contact):
        return
    note = "Suivi interrompu depuis 20 minutes. Vérifie le terminal avant toute relance. Aucun travail n’a été rejoué."
    print(BUDGET['publish'](root,record,note,'continuity',call),flush=True)


def automatic_route(root, call, contact):
    """Standalone alerts cannot supply the incoming parent required by a channel."""
    state = call('sohub_status',{})
    guide = root/'docs/agent.md'
    lines = state['content'][0]['text'].splitlines()
    expected = f'Read {guide} and confirm this contact with sohub_route using final=automatic.'
    if (state['isError'] or 'Paired contact: '+contact not in lines or expected not in lines
            or any('using final=post.' in line for line in lines)):
        return False
    guide.read_text()
    return not call('sohub_route',dict(contact=contact,final='automatic'))['isError']


def monitor(directory, record, pid):
    with (directory/(record['plan']+'.watch')).open('a') as lock:
        fcntl.flock(lock,fcntl.LOCK_EX|fcntl.LOCK_NB)
        fd = os.pidfd_open(pid)
        try:
            print('Watching approved holder',flush=True)
            while True:
                ready,_,_ = select.select([fd],[],[],30)
                state = observe(directory, record, not ready, time.time())
                if state != 'running':
                    if state != 'closed':
                        alert(directory, record, state)
                    return
        finally:
            os.close(fd)


def main(args):
    os.umask(0o077)
    directory = POLICY['home']()
    record = json.loads(POLICY['private'](directory/'active.json'))
    POLICY['require_owner'](record)
    if record['approval']!='GO' or 'continuity' not in record['scope']:
        raise ValueError()
    if args == ['pulse']:
        (directory/(record['plan']+'.pulse')).touch()
    elif args == ['monitor']:
        client = runpy.run_path(str(DEV/'agent.py'))
        monitor(directory, record, client['nearest_client']())
    else:
        raise ValueError()


if __name__ == '__main__':
    try:
        main(sys.argv[1:])
    except (OSError,ValueError,TypeError,KeyError,sp.SubprocessError):
        sys.exit('Monitor unavailable. Check the current approval and any pending alarm.')
