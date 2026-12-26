#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Read-only SoHub development checks. Do not collect terminal contents or credentials."""
import http.client as http
import json
import os
from pathlib import Path
import re
import subprocess
import sys
import time
import uuid
from urllib.parse import urlsplit

ROOT = Path(__file__).resolve().parents[2]
PRIVATE = ROOT / 'local/forge'
SETTINGS = PRIVATE / 'link.conf'
SOCKET = PRIVATE / 'link.sock'


def binding(*, renewal=False, local_attachment=False):
    if SETTINGS.is_symlink() or not SETTINGS.is_file() or SETTINGS.stat().st_uid != os.getuid() or SETTINGS.stat().st_mode & 0o077:
        raise ValueError('Private configuration required')
    binary, socket, pane, log, actor, org, label, until = SETTINGS.read_text().splitlines()
    thread = str(uuid.UUID((ROOT / 'local/supervisor/thread').read_text().strip()))
    if not (re.fullmatch(r'%[0-9]+', pane) and Path(socket).is_socket() and Path(socket).is_absolute()
            and Path(socket).stat().st_uid == os.getuid() and Path(binary).resolve() == Path(binary)
            and Path(binary).name == 'codex' and os.access(binary, os.X_OK)
            and Path(log).resolve() == Path(log) and Path(log).is_file()
            and Path(log).name.endswith('-' + thread + '.jsonl') and Path(log).name.startswith('rollout-')
            and str(uuid.UUID(actor)) == actor and str(uuid.UUID(org)) == org
            and 0 < len(label.encode()) <= 90 and label.isprintable()
            and (local_attachment or time.time() + (-120 if renewal else 60) < int(until) <= time.time() + 86400)):
        raise ValueError('Invalid or expired link')
    return binary, socket, pane, log, actor, org, label, int(until)


def output(*args):
    return subprocess.check_output(args, cwd=ROOT, timeout=12, stderr=subprocess.DEVNULL, text=True).strip()


def rollout_files(directory):
    logs = set()
    for fd in directory.iterdir():
        try:
            path = Path(os.readlink(fd))
        except FileNotFoundError:
            # Unrelated descriptors may close between listing and inspection.
            continue
        if path.match('rollout-*.jsonl'):
            logs.add(path)
    return logs


def belongs_to_root(root, logs):
    """Only direct children of the pinned root may coexist with its descriptor."""
    if root not in logs:
        return False
    thread = root.stem[-36:]
    for path in logs - {root}:
        try:
            child = str(uuid.UUID(path.stem[-36:]))
            if (child == thread or not path.name.endswith('-'+child+'.jsonl')
                    or path.resolve() != path or not path.is_file() or path.stat().st_uid != root.stat().st_uid):
                return False
            with path.open('rb') as stream:
                raw = stream.readline(1048576)
            if not raw.endswith(b'\n'):
                return False
            row = json.loads(raw)
            meta = row['payload']
            spawn = meta['source']['subagent']['thread_spawn']
            if (row['type'] != 'session_meta' or meta['id'] != child
                    or type(spawn['depth']) is not int or spawn['depth'] != 1
                    or spawn['parent_thread_id'] != thread):
                return False
        except (OSError, KeyError, TypeError, ValueError):
            return False
    return True


def check_target(allow_paused=False, *, renewal=False, local_attachment=False):
    binary, socket, pane, log, *_ = binding(renewal=renewal, local_attachment=local_attachment)
    data = output('tmux', '-S', socket, 'display-message', '-p', '-t', pane,
                  '#{pid}|#{session_id}|#{pane_id}|#{pane_pid}|#{pane_current_command}|#{pane_dead}|#{pane_in_mode}|#{synchronize-panes}')
    server, session, current, pid, command, dead, mode, sync = data.split('|')
    if current != pane or command != 'codex' or dead != '0' or not pid.isdigit():
        raise ValueError('Pane unavailable')
    permitted = ('0', '1') if allow_paused else ('0',)
    if mode not in permitted or sync not in permitted:
        raise ValueError('Pane unavailable')
    leader = Path('/proc', pid)
    fields = (leader/'stat').read_text().split()
    if fields[1] != '(bash)' or fields[5] != pid or fields[7] == pid or not fields[7].isdigit():
        raise ValueError('Invalid leader')
    child = Path('/proc', fields[7])
    status = (child/'stat').read_text().split()
    if (status[3] != pid or status[4] != child.name or status[5] != pid or status[6] != fields[6]
            or status[7] != child.name or (child/'exe').resolve() != Path(binary)
            or (child/'cwd').resolve() != ROOT):
        raise ValueError('Unexpected foreground job')
    if not belongs_to_root(Path(log), rollout_files(child/'fd')):
        raise ValueError('Wrong conversation')
    endpoint, transcript = Path(socket).stat(), Path(log).stat()
    return (server, session, current, pid, fields[21], child.name, status[21],
            endpoint.st_dev, endpoint.st_ino, transcript.st_dev, transcript.st_ino)


def route(host, path, status, *, redirect=None, gateway=False):
    # No credentials. Check the first response only, never follow sign-in links.
    if gateway:
        connection = http.HTTPSConnection(host, timeout=5)
        headers = {}
    else:
        connection = http.HTTPConnection('127.0.0.1', 8101, timeout=5)
        headers = {'Host': host, 'X-Forwarded-Proto': 'https'}
    try:
        connection.request('GET', path, headers=headers)
        response = connection.getresponse()
        if response.status != status:
            raise ValueError('Unexpected HTTP status')
        if redirect:
            dest = urlsplit(response.getheader('Location', ''))
            if (dest.scheme, dest.netloc, dest.path) != redirect:
                raise ValueError('Unexpected sign-in route')
    finally:
        connection.close()


def main():
    if len(sys.argv) != 1:
        sys.exit('Run without arguments.')
    hub, account = 'sohub.forge.sowapps.com', 'sohub-account.forge.sowapps.com'
    checks = [
        ('Compose definition', lambda: output('bash', 'scripts/dev/forge.sh', 'check')),
        ('Database and queue', lambda: output('bash', 'scripts/dev/forge.sh', 'health')),
        ('Browser gateway', lambda: route(hub, '/app/', 302, gateway=True, redirect=('', '', '/_login/'))),
        ('Application sign-in', lambda: route(hub, '/app/', 302, redirect=('https', account, '/authorize'))),
        ('Account page', lambda: route(account, '/sign-in', 200)),
        ('Anonymous queue access refused', lambda: route(hub, '/api/v1/deliveries.poll.v1', 401)),
        ('Private image location', lambda: route(hub, '/_sohub_images/00000000-0000-4000-8000-000000000000', 404)),
        ('Anonymous image access refused', lambda: route(hub, '/api/v1/images/00000000-0000-4000-8000-000000000000', 403)),
        ('Pinned foreground conversation', check_target),
        ('Dedicated link process', lambda: output('tmux', '-S', str(SOCKET), 'has-session', '-t', '=sohub-link')),
    ]
    failed = False
    for name, run in checks:
        try:
            run()
            print(name, 'OK')
        except (ValueError, OSError, http.HTTPException, subprocess.SubprocessError):
            failed = True
            print(name, 'unavailable')
    sys.exit(int(failed))


if __name__ == '__main__':
    main()
