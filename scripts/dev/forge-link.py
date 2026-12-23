#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Own just the prepared development link. No terminal input or Docker socket in the app."""
import hashlib
import json
import os
import uuid
from pathlib import Path
import runpy
import signal
import subprocess as sp
import sys
import time

CHECKS = runpy.run_path(str(Path(__file__).with_name('diagnose.py')))
ROOT, PRIVATE, SOCKET = (CHECKS[key] for key in ('ROOT', 'PRIVATE', 'SOCKET'))
MUX = ['tmux', '-S', str(SOCKET), '-f', '/dev/null']
SESSION = 'sohub-link'


def active():
    return sp.run([*MUX, 'has-session', '-t', '=' + SESSION], stderr=sp.DEVNULL).returncode == 0


def monitor(identity, messages):
    for attempt in range(3):
        try:
            if identity != CHECKS['check_target'](allow_paused=True):
                raise ValueError('Target changed')
            return
        except ValueError:
            messages.write(b'Target changed, expired or no longer available.\n')
            raise
        except (OSError, sp.SubprocessError):
            if attempt == 2:
                messages.write(b'Unable to verify target after three checks.\n')
                raise
            time.sleep(.25)


def receipt(ledger, log, message):
    """Match the exact terminal receipt and durable transmission before replacing a driver."""
    if str(uuid.UUID(message)) != message or ledger.is_symlink() or ledger.stat().st_mode & 0o077:
        raise ValueError('Private ledger required')
    matches = []
    for path in ledger.iterdir():
        if path.is_symlink() or not path.is_file() or path.stat().st_size > 65536:
            continue
        data = path.read_bytes()
        if not data.endswith(b'\n'):
            continue
        row = json.loads(data.splitlines()[-1])
        if row.get('message') == message and row.get('state') == 'transmitted':
            matches.append(row)
    record, = matches
    thread = Path(log).stem[-36:]
    line = offset = turn = None
    with open(log, 'rb') as stream:
        stream.seek(max(0, os.fstat(stream.fileno()).st_size - 32*1024*1024))
        if stream.tell():
            stream.readline()
        while True:
            start = stream.tell()
            raw = stream.readline()
            if not raw:
                break
            if not raw.endswith(b'\n'):
                raise ValueError('Incomplete transcript')
            if b'"event_msg"' not in raw:
                continue
            entry = json.loads(raw)
            if entry.get('type') != 'event_msg':
                continue
            event = entry['payload']
            kind = event['type']
            if kind == 'task_started':
                turn = event.get('turn_id')
                offset, line = start, None
                if event.get('root_turn_id') != turn:
                    turn = None
            if event.get('thread_id', thread) != thread or kind in ('task_complete', 'task_aborted', 'turn_aborted'):
                turn = None
            if turn and kind == 'item_completed' and event['item'].get('type') == 'UserMessage':
                content = event['item']['content']
                if (line is not None or len(content) != 1 or content[0].get('type') != 'text'
                        or event.get('turn_id') != turn or event.get('root_turn_id', turn) != turn
                        or event.get('thread_id') != thread):
                    turn = None
                else:
                    line = content[0]['text']
    if not turn or not line or not line.startswith(": '[SoHub " + message + "] ") or len(line.encode()) > 1024:
        raise ValueError('Unconfirmed active turn')
    return dict(record, offset=offset, literal=hashlib.sha256(line.encode()).hexdigest()), line


def handover(identity, ledger, log, message, compose, env, actor, org, label, deadline, apply):
    pin, line = receipt(ledger, log, message)
    pin.update(actor=actor, org=org, label=label, deadline=deadline)
    if not active() or identity != CHECKS['check_target']() or (ledger/(pin['contact']+'.sock')).exists():
        raise ValueError('Unexpected driver')
    mode = 'apply' if apply else 'check'
    result = sp.run([*compose, 'php', 'scripts/refresh.php', mode], env=env, check=True, timeout=15,
                    input=json.dumps(pin).encode()+b'\n', stdout=sp.PIPE, stderr=sp.DEVNULL)
    if not apply:
        if json.loads(result.stdout) != {'ready': True}:
            raise ValueError('Handover refused')
        print('Pinned driver ready for handover.')
        return
    package = dict(pin, line=line, **json.loads(result.stdout))
    # Retired credentials make the old driver leave without ending the contact.
    for _ in range(120):
        if not active():
            break
        time.sleep(.25)
    if active() or identity != CHECKS['check_target']():
        raise ValueError('Original driver not released')
    sp.run([*MUX, 'rename-session', '-t', '=' + SESSION + '-update', SESSION], check=True)
    return json.dumps(package, ensure_ascii=False).encode()+b'\n'


def serve(message=None, check=False):
    identity = CHECKS['check_target']()
    binary, socket, pane, log, actor, org, label, until = CHECKS['binding']()
    ledger = PRIVATE / 'ledger'
    ledger.mkdir(mode=0o700, exist_ok=True)
    env = dict(PATH='/usr/local/bin:/usr/bin:/bin', HOME=str(Path.home()),
               DOCKER_HOST='unix:///run/user/%s/docker.sock' % os.getuid(), COMPOSE_DISABLE_ENV_FILE='1')
    deadline = time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime(until))
    compose = ['docker', 'compose', '--project-name', 'sohub', '--file', 'docker/compose.forge.yaml',
               '--env-file', 'local/forge/instance.env', 'exec', '-T', '--user', 'www-data', 'sohub',
               ]
    package = None
    if message:
        package = handover(identity, ledger, log, message, compose, env, actor, org, label, deadline, not check)
        if check:
            return 0
    compose.extend(['php', 'scripts/offer.php', actor, org, label, deadline])
    host = dict(env, SOHUB_ORIGIN='https://sohub.forge.sowapps.com',
                SOHUB_MCP_ORIGIN='https://sohub-mcp.forge.sowapps.com',
                SOHUB_FORGE_LOOPBACK='1', SOHUB_CODEX_BASH_CHILD='1', SOHUB_SESSION_STEERING='1', SOHUB_SESSION_IMAGES='1',
                 SOHUB_SESSION_SHARING='1', SOHUB_SESSION_OUTBOUND='1')
    if package:
        host['SOHUB_DRIVER_HANDOVER'] = '1'
    link = ['bash', '-ec', 'if [[ -f local/runtime/env.sh ]]; then source local/runtime/env.sh; fi; '
            'exec php scripts/link.php "$@"', 'sohub-link', 'codex', binary, socket, pane, log, str(ledger), label, deadline]

    def stop(*_):
        raise SystemExit(0)

    signal.signal(signal.SIGHUP, stop)
    signal.signal(signal.SIGTERM, stop)
    with (PRIVATE/'link.log').open('wb') as messages:
        offer = None if package else sp.Popen(compose, env=env, stdin=sp.PIPE, stdout=sp.PIPE, stderr=messages)
        driver = None
        try:
            driver = sp.Popen(link, env=host, stdin=sp.PIPE if package else offer.stdout, stdout=messages, stderr=messages)
            if package:
                driver.stdin.write(package)
                driver.stdin.close()
                del package
            else:
                offer.stdout.close()
            while driver.poll() is None:
                if not offer or offer.poll() is None:
                    monitor(identity, messages)
                time.sleep(3)
            if driver.returncode:
                messages.write(b'Local driver exited unsuccessfully.\n')
            return driver.returncode
        finally:
            if offer:
                offer.stdin.close()
            for process in [driver, offer]:
                if process and process.poll() is None:
                    process.terminate()
                    try:
                        process.wait(timeout=8)
                    except sp.TimeoutExpired:
                        process.kill()


def main():
    os.chdir(ROOT)
    os.umask(0o077)
    upgrade = len(sys.argv) == 3 and sys.argv[1] in ('check-upgrade', 'upgrade', '_upgrade')
    if not upgrade and (len(sys.argv) != 2 or sys.argv[1] not in ('start', 'stop', 'status', '_serve')):
        sys.exit('Usage: python3 -IB scripts/dev/forge-link.py start|stop|status|check-upgrade MESSAGE|upgrade MESSAGE')
    if PRIVATE.is_symlink() or PRIVATE.stat().st_uid != os.getuid() or PRIVATE.stat().st_mode & 0o077:
        sys.exit('Expected a private development directory.')
    if upgrade:
        message = str(uuid.UUID(sys.argv[2]))
        if sys.argv[1] == '_upgrade':
            return serve(message)
        serve(message, check=True)
        if sys.argv[1] == 'check-upgrade':
            return 0
        sp.run([*MUX, 'new-session', '-d', '-s', SESSION + '-update', '-c', str(ROOT),
                sys.executable, '-IB', str(Path(__file__).resolve()), '_upgrade', message], check=True)
        for _ in range(160):
            time.sleep(.25)
            if active() and any((PRIVATE/'ledger').glob('*.sock')):
                print('Session upgraded.')
                return 0
        sys.exit('Handover not confirmed. Inspect local status before any retry.')
    if sys.argv[1] == '_serve':
        return serve()
    if sys.argv[1] == 'stop':
        if active():
            sp.run([*MUX, 'kill-session', '-t', '=' + SESSION], check=True)
        return 0
    if sys.argv[1] == 'start' and not active():
        CHECKS['check_target']()
        (PRIVATE/'link.log').write_bytes(b'')
        sp.run([*MUX, 'new-session', '-d', '-s', SESSION, '-c', str(ROOT),
                sys.executable, '-IB', str(Path(__file__).resolve()), '_serve'], check=True)
        for _ in range(24):
            time.sleep(.5)
            log = PRIVATE/'link.log'
            if not active() or (log.is_file() and b'Waiting for device approval.' in log.read_bytes()[-4096:]):
                break
    if not active():
        sys.exit('Link inactive.')
    log = (PRIVATE/'link.log').read_bytes()[-4096:]
    if b'Session registered.' in log or b'Reply confirmed.' in log:
        print('Session registered.')
    elif b'Waiting for the original pane to resume.' in log:
        print('Waiting for the original pane to resume.')
    elif b'Waiting for device approval.' in log:
        print('Waiting for device approval.')
    else:
        sys.exit('Link state unavailable.')


if __name__ == '__main__':
    try:
        sys.exit(main())
    except (ValueError, OSError, sp.SubprocessError):
        sys.exit('Check the local configuration, process and private log.')
