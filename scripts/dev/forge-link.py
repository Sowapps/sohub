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

driver = runpy.run_path(str(Path(__file__).with_name('driver.py')))
supervise = driver['supervise']
CHECKS = runpy.run_path(str(Path(__file__).with_name('diagnose.py')))
ROOT, PRIVATE, SOCKET = (CHECKS[key] for key in ('ROOT', 'PRIVATE', 'SOCKET'))
MUX = ['tmux', '-S', str(SOCKET), '-f', '/dev/null']
SESSION = 'sohub-link'
WATCH = SESSION + '-renew'


def active(name=SESSION):
    return sp.run([*MUX, 'has-session', '-t', '=' + name], stderr=sp.DEVNULL).returncode == 0


def monitor(identity, messages):
    for attempt in range(3):
        try:
            if identity != CHECKS['check_target'](allow_paused=True, renewal=True):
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


def transmission(ledger, message):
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
    return record


def receipt(ledger, log, message):
    """Match the exact terminal receipt and durable transmission before replacing a driver."""
    record = transmission(ledger, message)
    thread = Path(log).stem[-36:]
    line = offset = turn = None
    with open(log, 'rb') as stream:
        size = os.fstat(stream.fileno()).st_size
        if size > 32*1024*1024:
            locate = runpy.run_path(str(Path(__file__).with_name('queued.py')))['last_lifecycle']
            stream.seek(locate(stream,size))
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


def completed_receipt(ledger, log):
    """Only a completed, durably transmitted turn on this exact root may be left behind."""
    contact, instance = current_pair(ledger)
    thread = str(uuid.UUID(Path(log).stem[-36:]))
    turn = candidate = completed = None
    with open(log, 'rb') as stream:
        stream.seek(max(0, os.fstat(stream.fileno()).st_size - 64*1024*1024))
        if stream.tell():
            stream.readline()
        for raw in stream:
            if not raw.endswith(b'\n'):
                raise ValueError('Incomplete transcript')
            if b'"event_msg"' not in raw or (b'[SoHub ' not in raw and b'task_complete' not in raw
                                             and b'task_started' not in raw):
                continue
            row = json.loads(raw)
            if row.get('type') != 'event_msg':
                continue
            event = row['payload']
            kind = event['type']
            if kind == 'task_started':
                turn = event.get('turn_id')
            if kind == 'item_completed' and event['item'].get('type') == 'UserMessage':
                content = event['item']['content']
                if len(content) != 1 or content[0].get('type') != 'text':
                    continue
                line = content[0]['text']
                if not line.startswith(": '[SoHub "):
                    continue
                if (not turn or event.get('turn_id') != turn or event.get('thread_id') != thread
                        or event.get('root_turn_id', turn) != turn):
                    raise ValueError('Unverified thread')
                message = str(uuid.UUID(line.split(' ', 2)[2].split(']', 1)[0]))
                candidate = turn, message, hashlib.sha256(line.encode()).hexdigest()
                completed = None
            if kind == 'task_complete' and candidate and candidate[0] == event.get('turn_id') == turn:
                completed = candidate
                turn = None
    if not completed or turn is not None:
        raise ValueError('No completed transmission or a newer task has started')
    _, message, literal = completed
    record = transmission(ledger, message)
    if (record['contact'], record['instance']) != (contact, instance):
        raise ValueError('Another publisher')
    key = hashlib.sha256(('sohub.thread.v1/codex/'+thread).encode()).hexdigest()
    return dict(record, literal=literal, completed_thread=key)


def handover(identity, ledger, log, message, compose, env, actor, org, label, deadline, apply):
    reload = message == 'completed'
    if reload:
        pin, line = completed_receipt(ledger, log), None
    else:
        pin, line = receipt(ledger, log, message)
    pin.update(guide=str(ROOT/'docs/agent.md'),actor=actor, org=org, label=label, deadline=deadline)
    modern = (ledger/(pin['contact']+'.sock')).is_socket()
    if modern and not reload:
        if current_pair(ledger) != (pin['contact'],pin['instance']):
            raise ValueError('Wrong active session')
        thread = str(uuid.UUID(Path(log).stem[-36:]))
        pin['active_thread'] = hashlib.sha256(('sohub.thread.v1/codex/'+thread).encode()).hexdigest()
    if not active() or identity != CHECKS['check_target']() or (reload and not modern):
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


def runtime(until):
    env = dict(PATH='/usr/local/bin:/usr/bin:/bin', HOME=str(Path.home()),
               DOCKER_HOST='unix:///run/user/%s/docker.sock' % os.getuid(), COMPOSE_DISABLE_ENV_FILE='1')
    deadline = time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime(until))
    compose = ['docker', 'compose', '--project-name', 'sohub', '--file', 'docker/compose.forge.yaml',
               '--env-file', 'local/forge/instance.env', 'exec', '-T', '--user', 'www-data', 'sohub',
               ]
    return compose, env, deadline


def current_pair(ledger):
    """Only a live local publisher with an unambiguous transmission can be renewed."""
    if ledger.is_symlink() or ledger.stat().st_uid != os.getuid() or ledger.stat().st_mode & 0o077:
        raise ValueError('Private ledger required')
    publisher, = ledger.glob('*.sock')
    if publisher.is_symlink() or not publisher.is_socket() or publisher.stat().st_uid != os.getuid():
        raise ValueError('Expected a local publisher')
    contact = str(uuid.UUID(publisher.stem))
    instances = set()
    for path in ledger.iterdir():
        if path.is_symlink() or not path.is_file() or path.stat().st_size > 65536:
            continue
        data = path.read_bytes()
        if data.endswith(b'\n'):
            row = json.loads(data.splitlines()[-1])
            if row.get('contact') == contact and row.get('state') == 'transmitted':
                instances.add(str(uuid.UUID(row['instance'])))
    instance, = instances
    return contact, instance


def eligible(values, pair, closed=False):
    *_, actor, org, label, until = values
    compose, env, deadline = runtime(until)
    result = sp.run([*compose, 'php', 'scripts/offer.php', actor, org, label, deadline, *pair, '--closed' if closed else '--check'],
                    env=env, timeout=15, check=True, stdout=sp.PIPE, stderr=sp.DEVNULL)
    if result.stdout != b'Eligible pairing.\n':
        raise ValueError('Pairing unavailable')


def await_expiry(values, identity):
    until = values[-1]
    while True:
        remaining = until - time.time()
        if remaining > 60 and not active():
            raise ValueError('Link stopped early')
        if remaining <= 0:
            break
        time.sleep(min(20, remaining))
    for _ in range(30):
        if not active():
            break
        time.sleep(1)
    if (active() or CHECKS['binding'](renewal=True) != values
            or CHECKS['check_target'](renewal=True) != identity):
        raise ValueError('Original target unavailable')


def watch():
    values = CHECKS['binding']()
    identity = CHECKS['check_target'](allow_paused=True)
    pair = current_pair(PRIVATE/'ledger')
    eligible(values, pair)
    sp.run([*MUX, 'set-option', '-t', '=' + WATCH + ':', '@prepared', 'yes'], check=True)
    await_expiry(values, identity)
    eligible(values, pair)
    sp.run([*MUX, 'rename-session', '-t', '=' + WATCH, SESSION], check=True)
    if CHECKS['binding'](renewal=True) != values or CHECKS['check_target'](renewal=True) != identity:
        raise ValueError('Target changed')
    return proposal(values, pair, identity)


def reconnect(message):
    values = CHECKS['binding']()
    identity = CHECKS['check_target']()
    record = transmission(PRIVATE/'ledger', message)
    pair = str(uuid.UUID(record['contact'])), str(uuid.UUID(record['instance']))
    # A stopped driver has no socket. Require an actual receipt in this conversation.
    thread = Path(values[3]).stem[-36:]
    marker = ": '[SoHub " + message + "] "
    found = 0
    with open(values[3], 'rb') as stream:
        for raw in stream:
            if marker.encode() not in raw:
                continue
            row = json.loads(raw)
            event = row.get('payload', {})
            item = event.get('item', {})
            if (row.get('type') == 'event_msg' and event.get('type') == 'item_completed'
                    and event.get('thread_id') == thread and item.get('type') == 'UserMessage'
                    and any(part.get('text','').startswith(marker) for part in item.get('content', []))):
                found += 1
    if found != 1 or active(WATCH):
        raise ValueError('Missing unique original receipt')
    eligible(values, pair, closed=True)
    if CHECKS['binding']() != values or CHECKS['check_target']() != identity:
        raise ValueError('Target changed')
    return proposal(values, pair, identity)


def proposal(values, pair, identity):
    settings = CHECKS['SETTINGS']
    pending = settings.with_name(str(uuid.uuid4()))
    with pending.open('x') as file:
        print(*values[:-1], int(time.time()) + 86400, sep='\n', file=file)
    os.replace(pending, settings)
    return serve(renewal=pair, expected=identity)


def prepared():
    return sp.run([*MUX, 'show-options', '-qv', '-t', '=' + WATCH + ':', '@prepared'],
                  stderr=sp.DEVNULL, stdout=sp.PIPE).stdout.strip() == b'yes'


def serve(message=None, check=False, *, renewal=(), expected=None, package=None, resume_turns=None):
    identity = CHECKS['check_target']()
    if (renewal or package) and identity != expected:
        raise ValueError('Pairing target changed')
    binary, socket, pane, log, actor, org, label, until = CHECKS['binding']()
    ledger = PRIVATE / 'ledger'
    ledger.mkdir(mode=0o700, exist_ok=True)
    compose, env, deadline = runtime(until)
    if message:
        package = handover(identity, ledger, log, message, compose, env, actor, org, label, deadline, not check)
        if check:
            return 0
    wake = ([*compose, 'php', 'scripts/delivery-wake.php'], org)
    compose.extend(['php', 'scripts/offer.php', actor, org, label, deadline, *renewal])
    host = dict(env, SOHUB_ORIGIN='https://sohub.forge.sowapps.com',
                SOHUB_MCP_ORIGIN='https://sohub-mcp.forge.sowapps.com',
                SOHUB_FORGE_LOOPBACK='1', SOHUB_CODEX_BASH_CHILD='1', SOHUB_SESSION_STEERING='1', SOHUB_SESSION_IMAGES='1',
                 SOHUB_SESSION_SHARING='1', SOHUB_SESSION_OUTBOUND='1', SOHUB_SESSION_CAPTURE='1',
                SOHUB_AGENT_GUIDE=str(ROOT/'docs/agent.md'),
                SOHUB_SESSION_ACTIVITY='1', SOHUB_SESSION_SERVER='Forge', SOHUB_SESSION_PROJECT='SoHub')
    if package:
        host['SOHUB_DRIVER_HANDOVER'] = '1'
    link = ['bash', '-ec', 'if [[ -f local/runtime/env.sh ]]; then source local/runtime/env.sh; fi; '
            'exec php scripts/link.php "$@"', 'sohub-link', 'codex', binary, socket, pane, log, str(ledger), label, deadline]

    def stop(*_):
        raise SystemExit(0)

    signal.signal(signal.SIGHUP, stop)
    signal.signal(signal.SIGTERM, stop)
    def recheck():
        if CHECKS['binding']() != (binary, socket, pane, log, actor, org, label, until) or identity != CHECKS['check_target']():
            raise ValueError('Pending target changed')

    def extend(previous, packet):
        nonlocal until
        renewed = driver['renew_lease'](runtime(previous)[0],env,CHECKS['SETTINGS'],recheck,previous,packet)
        if renewed:
            until = renewed
        return renewed

    with (PRIVATE/'link.log').open('wb') as messages:
        return supervise(compose, env, link, host, messages, lambda: monitor(identity, messages),
                         recheck, until, package, renew=extend, resume_turns=resume_turns, wake=wake)


def publisher_identity():
    for path in (PRIVATE/'ledger').glob('*.sock'):
        if path.is_socket():
            return path.stat().st_ino, path.stat().st_ctime_ns
    return None


def main():
    os.chdir(ROOT)
    os.umask(0o077)
    resume = len(sys.argv) == 3 and sys.argv[1] in ('reconnect', '_reconnect')
    upgrade = len(sys.argv) == 3 and sys.argv[1] in ('check-upgrade', 'upgrade', '_upgrade')
    if not resume and not upgrade and (len(sys.argv) != 2 or sys.argv[1] not in ('start', 'stop', 'status', 'watch', '_watch', '_serve')):
        sys.exit('Usage: python3 -IB scripts/dev/forge-link.py start|stop|status|watch|reconnect MESSAGE|check-upgrade MESSAGE|upgrade MESSAGE')
    if PRIVATE.is_symlink() or PRIVATE.stat().st_uid != os.getuid() or PRIVATE.stat().st_mode & 0o077:
        sys.exit('Expected a private development directory.')
    if resume:
        message = str(uuid.UUID(sys.argv[2]))
        if sys.argv[1] == '_reconnect':
            return reconnect(message)
        if active() or active(WATCH):
            sys.exit('Link already managed.')
        CHECKS['check_target']()
        (PRIVATE/'link.log').write_bytes(b'')
        sp.run([*MUX, 'new-session', '-d', '-s', SESSION, '-c', str(ROOT),
                sys.executable, '-IB', str(Path(__file__).resolve()), '_reconnect', message], check=True)
        for _ in range(64):
            time.sleep(.25)
            if not active():
                break
            if b'Waiting for device approval.' in (PRIVATE/'link.log').read_bytes()[-4096:]:
                print('Waiting for original device approval.')
                return 0
        sys.exit('No renewal confirmed. Check local status.')
    if upgrade:
        message = 'completed' if sys.argv[2] == 'completed' else str(uuid.UUID(sys.argv[2]))
        sp.run([sys.executable, '-IB', 'scripts/dev/authority.py', 'continuity'], check=True)
        old = publisher_identity()
        if sys.argv[1] == '_upgrade':
            return serve(message)
        serve(message, check=True)
        if sys.argv[1] == 'check-upgrade':
            return 0
        sp.run([*MUX, 'new-session', '-d', '-s', SESSION + '-update', '-c', str(ROOT),
                sys.executable, '-IB', str(Path(__file__).resolve()), '_upgrade', message], check=True)
        for _ in range(160):
            time.sleep(.25)
            if active() and (new := publisher_identity()) and new != old and not active(SESSION+'-update'):
                print('Session upgraded.')
                return 0
        sys.exit('Handover not confirmed. Inspect local status before any retry.')
    if sys.argv[1] == '_watch':
        return watch()
    if sys.argv[1] == 'watch':
        if not active():
            sys.exit('Link inactive.')
        if not active(WATCH):
            sp.run([*MUX, 'new-session', '-d', '-s', WATCH, '-c', str(ROOT),
                    sys.executable, '-IB', str(Path(__file__).resolve()), '_watch'], check=True)
        for _ in range(64):
            if prepared():
                print('One renewal proposal scheduled. Device approval required.')
                return 0
            if not active(WATCH):
                break
            time.sleep(.25)
        sys.exit('Renewal preparation unavailable.')
    if sys.argv[1] == '_serve':
        return serve()
    if sys.argv[1] == 'stop':
        if active(WATCH):
            sp.run([*MUX, 'kill-session', '-t', '=' + WATCH], check=True)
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
    if prepared():
        print('Renewal proposal scheduled.')
    if not active():
        sys.exit('Link inactive.')
    log = (PRIVATE/'link.log').read_bytes()[-4096:]
    if log.rfind(b'Reconnecting the same session.') > max(log.rfind(b'Session registered.'),log.rfind(b'Reply confirmed.')):
        print('Reconnecting.')
    elif b'Session registered.' in log or b'Reply confirmed.' in log:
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
