#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Select a bound conversation. Selection never transfers the project."""
import fcntl
import json
import os
from pathlib import Path
import runpy
import shutil
import stat
import subprocess as sp
import sys
import tempfile
import uuid

ROOT = Path(__file__).resolve().parents[2]
CLIENTS = {'codex': 'thread', 'claude': 'claude-thread'}


def git(*args):
    return sp.check_output(['git', *args], cwd=ROOT, text=True, timeout=30).strip()


def home():
    result = sp.run(['git', 'config', '--local', '--get', 'sohub.supervisorRoot'],
                    cwd=ROOT, capture_output=True, text=True, check=False)
    if result.returncode == 1 and not result.stderr:
        return None
    root = Path(result.stdout.strip())
    if result.returncode or not root.is_absolute() or root.resolve() != root:
        raise ValueError('Invalid supervision root')
    directory = root / 'local/supervisor'
    if directory.resolve() != directory or not directory.is_dir() or directory.stat().st_uid != os.getuid():
        raise ValueError('Restore the supervision record')
    return directory


def private(path):
    info = path.lstat()
    if not stat.S_ISREG(info.st_mode) or info.st_uid != os.getuid() or info.st_mode & 0o077:
        raise ValueError('Private file required')
    return path.read_text().strip()


def binding(directory, client):
    value = private(directory / CLIENTS[client])
    if str(uuid.UUID(value)) != value:
        raise ValueError('Invalid thread')
    return value


def holder(directory):
    client = private(directory / 'holder')
    binding(directory, client)
    return client


def caller(directory, expected):
    if expected != holder(directory):
        raise ValueError('Not the holder')
    thread = binding(directory, expected)
    if expected == 'codex':
        if os.getenv('CODEX_THREAD_ID') != thread:
            raise ValueError('Wrong supervisor thread')
        return
    pid = os.getppid()
    binary = Path(shutil.which('claude') or '/missing').resolve()
    for _ in range(64):
        if pid <= 1:
            break
        process = Path('/proc', str(pid))
        if (process/'exe').resolve() == binary:
            args = (process/'cmdline').read_bytes().split(b'\0')
            if any(k in (b'--session-id', b'--resume', b'-r') and v == thread.encode()
                   for k, v in zip(args, args[1:])):
                return
            break
        pid = int((process/'stat').read_text().rpartition(')')[2].split()[1])
    raise ValueError('Wrong Claude process')


def require_owner(record):
    directory = home()
    if directory is None:
        raise ValueError('Set the supervision root first')
    caller(directory, record['holder'])
    current = json.loads(private(directory / 'active.json'))
    for field in ('plan', 'base', 'version', 'approval', 'scope', 'holder', 'evidence'):
        if current[field] != record[field]:
            raise ValueError('Divergent plan')


def transfer(directory, old, new, plan):
    if directory != ROOT/'local/supervisor' or old == new or not plan.isalpha() or not plan.isupper():
        raise ValueError('Invalid transfer')
    # Serialize role changes. The active plan must have been archived already.
    with os.fdopen(os.open(directory/'handover.lock',
            os.O_RDWR | os.O_CREAT | os.O_NOFOLLOW, 0o600), 'r+b') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        caller(directory, old)
        binding(directory, new)
        record = json.loads(private(directory / (plan+'.closed.json')))
        head = git('rev-parse', 'HEAD')
        if (os.path.lexists(directory/'active.json') or record['plan'] != plan
                or record['approval'] != 'GO' or record['holder'] != old
                or record['transferTo'] != new or 'handover' not in record['scope']
                or record['verified'] != head or record['review']['revision'] != head
                or not record['evidence'] or not record['readiness'].strip()
                or record['targetThread'] != binding(directory, new) or git('symbolic-ref', '--short', 'HEAD') != 'main'
                or git('ls-remote', 'origin', 'refs/heads/main') != head+'\trefs/heads/main'):
            raise ValueError('Unverified transfer')
        git('cat-file', '-e', 'HEAD:notes/handover/'+plan+'.md')
        with tempfile.NamedTemporaryFile(dir=directory, mode='w', delete=False) as out:
            out.write(new+'\n')
            out.flush()
            os.fsync(out.fileno())
        if (holder(directory) != old or os.path.lexists(directory/'active.json')
                or git('rev-parse', 'HEAD') != head or binding(directory, new) != record['targetThread']):
            raise ValueError('State changed')
        os.replace(out.name, directory/'holder')
        print('Holder:', holder(directory))


def attach(client, directory, thread):
    # Reuse a live pane instead of resuming the same transcript twice.
    if client == 'codex':
        probe = runpy.run_path(str(ROOT/'scripts/dev/diagnose.py'))
        if not probe['SETTINGS'].exists():
            return
        socket = probe['SETTINGS'].read_text().splitlines()[1]
        if not Path(socket).exists():
            return
        target = probe['check_target'](allow_paused=True)[1]
    else:
        socket = str(directory/'claude.sock')
        if not os.path.lexists(socket):
            return
        pid, target = sp.check_output(['tmux','-S',socket,'display-message','-p',
                '-t','adp-sohub-claude','#{pane_pid} #{session_id}'], text=True).split()
        proc = Path('/proc',pid)
        args = (proc/'cmdline').read_bytes().split(b'\0')
        if ((proc/'exe').resolve() != Path(shutil.which('claude')).resolve()
                or (proc/'cwd').resolve() != ROOT or not any(
                    k in (b'--session-id', b'--resume') and v == thread.encode()
                    for k,v in zip(args,args[1:]))):
            raise ValueError('Changed pane')
    os.execvp('tmux', ['tmux','-S',socket,'attach-session','-t',target])


def main(args):
    directory = home()
    if directory != ROOT/'local/supervisor':
        raise ValueError('Select the primary checkout')
    if len(args) == 4 and args[0] == '--transfer':
        return transfer(directory, *args[1:])
    current = holder(directory)
    if args == ['--status']:
        print('Holder:', current, '| Binding configured. Liveness and phone access checked separately.')
        return
    if len(args) > 1 or (args and args[0] not in CLIENTS) or not sys.stdin.isatty():
        raise ValueError('Expected an interactive terminal')
    client = args[0] if args else current
    thread = binding(directory, client)
    if client != current:
        print('Standby only. Opening a conversation does not transfer authority.', flush=True)
    attach(client, directory, thread)
    if client == 'claude':
        os.execvp('claude',['claude','--resume',thread])
    os.execvp('codex',['codex','resume','--sandbox','workspace-write','--no-alt-screen',
        '-c','model_reasoning_effort="high"','-c','tui.fullscreen_transcript=false',
        '-c','tui.status_line=["current-dir","git-branch","model-with-reasoning","context-used","five-hour-limit","weekly-limit"]',
        '-c','tui.status_line_use_colors=true',thread])


if __name__ == '__main__':
    try:
        main(sys.argv[1:])
    except (OSError, ValueError, KeyError, TypeError, IndexError, AttributeError, sp.SubprocessError):
        sys.exit('Cannot verify supervisor, binding or transfer. See scripts/dev/README.md.')
