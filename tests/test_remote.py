# @author Florent HAZARD <f.hazard@sowapps.com>
"""Standalone Linux link with an isolated tmux, a synthetic process and two local TLS sites."""
from http.server import BaseHTTPRequestHandler, HTTPServer
from pathlib import Path
import fcntl
import hashlib
import json
import runpy
import shutil
import signal
from unittest.mock import patch
import os
import ssl
import subprocess as sp
import sys
import tempfile
import threading
import time
import uuid

HOST = 'sh_' + '1' * 64
SESSION = 'sh_' + '2' * 64
CONTACT = str(uuid.uuid4())
POLL = '/api/v1/deliveries.poll.v1'


class Site(BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def send(self, code, payload, headers=None):
        body = json.dumps(payload).encode()
        self.send_response(code)
        for key, value in (headers or {}).items():
            self.send_header(key, value)
        self.send_header('Content-Type', 'application/json')
        self.send_header('Content-Length', str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def do_GET(self):
        if self.server.redirect:
            return self.send(302, {}, {'Location': self.server.origin + '/signin'})
        auth = self.headers.get('Authorization')
        if self.server.mcp and self.path == '/mcp' and auth is None:
            if self.server.on_probe:
                self.server.on_probe()
            challenge = 'Bearer resource_metadata="' + self.server.origin + '/.well-known/oauth-protected-resource/mcp"'
            return self.send(401, {}, {'WWW-Authenticate': challenge})
        selected = self.path == POLL + '?reception=' + CONTACT
        if not self.server.mcp and (self.path == POLL or selected):
            if auth is None:
                return self.send(401, dict(error=dict(code='unauthenticated')))
            if auth == 'Bearer ' + HOST:
                if self.server.faults:
                    fault = self.server.faults.pop(0)
                    if callable(fault):
                        fault()
                        return self.send(503, {})
                    if fault == 'disconnect':
                        self.close_connection = True
                        return
                    return self.send(fault, {})
                waiting = getattr(self.server, 'pending', None)
                items = [waiting] if waiting and (self.server.root/'paired').exists() else []
                page = dict(items=items)
                if selected:
                    page['reception'] = dict(contact_point_id=CONTACT, instance=self.server.instance,
                        settings={kind+suffix: 4096 if suffix == '_limit' else 'auto'
                                  for kind in ('text','image','form_file') for suffix in ('','_limit','_large')})
                self.send(200, dict(result=page))
                self.server.polled.set()
                return
        self.send(403, {})

    def do_POST(self):
        if self.server.mcp and self.path == '/mcp' and self.headers.get('Authorization') == 'Bearer ' + SESSION:
            call = json.loads(self.rfile.read(int(self.headers['Content-Length'])))
            if call['params']['name'] == 'sohub_1_agents_list_v1':
                assert call['params']['arguments'] == {'notices': True}
                receipt = dict(result=dict(items=[], messages=[]))
                return self.send(200, dict(jsonrpc='2.0', id=call['id'], result=dict(structuredContent=receipt)))
            assert call['method'] == 'tools/call' and call['params']['name'] == 'sohub_1_messages_send_v1'
            args = call['params']['arguments']
            self.server.writes.append(args['input'])
            receipt = dict(request_id=args['request_id'], result=dict(
                id=str(uuid.uuid4()), revision=1, conversation_id=str(uuid.uuid4()), state='recorded',
                expires_at=args['expires_at'], in_reply_to=args['input']['in_reply_to'],
                deliveries=[dict(id=str(uuid.uuid4()), revision=1, state='recorded')]))
            return self.send(200, dict(jsonrpc='2.0', id=call['id'], result=dict(structuredContent=receipt)))
        if self.server.mcp or self.headers.get('Authorization') != 'Bearer ' + HOST:
            return self.send(403, {})
        request = json.loads(self.rfile.read(int(self.headers['Content-Length'])))
        data = request['input']
        self.server.writes.append(data)
        if self.path == '/api/v1/sessions.register.v1':
            self.server.instance = data['instance']
            if self.server.lose_registration:
                self.close_connection = True
                return
            result = dict(id=str(uuid.uuid4()), contact_point_id=CONTACT,
                          credential=SESSION, valid_until=data['valid_until'])
            if data.get('outbound'):
                result['recipient_id'] = str(uuid.uuid4())
            if data.get('steering'):
                self.server.pending = dict(id=str(uuid.uuid4()), revision=1, instance=data['instance'],
                    expires_at=data['valid_until'], contact_point_id=CONTACT,
                    guide_at=time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime()))
        elif self.path == '/api/v1/deliveries.dispatch.v1':
            message = self.server.pending
            assert data['delivery_id'] == message['id']
            if self.server.lose_dispatch:
                self.close_connection = True
                return
            result = dict(id=message['id'], revision=2, attempt_id=str(uuid.uuid4()), instance=message['instance'],
                          contact_point_id=CONTACT, message_id=self.server.message, channel='web',
                          operation='messages.send', version=1, submit_before=request['expires_at'],
                          content=dict(type='text', version=1, text='Test mobile', timing='steer'))
            self.server.attempt = result['attempt_id']
        elif self.path == '/api/v1/deliveries.ack.v1':
            assert data['attempt_id'] == self.server.attempt and data['delivery_id'] == self.server.pending['id']
            self.server.pending = None
            self.server.evidence = data['evidence']
            result = dict(id=data['delivery_id'], attempt_id=data['attempt_id'], state=data['evidence'], revision=3)
        elif self.path == '/api/v1/sessions.end.v1':
            result = dict(id=CONTACT)
        else:
            return self.send(403, {})
        self.send(202, dict(request_id=request['request_id'], result=result))


def serve(tls, mcp=False):
    site = HTTPServer(('127.0.0.1', 0), Site)
    site.socket = tls.wrap_socket(site.socket, server_side=True)
    site.origin = 'https://127.0.0.1:' + str(site.server_port)
    site.mcp = mcp
    site.redirect = False
    site.on_probe = None
    site.faults = []
    site.lose_registration = False
    site.writes = []
    site.polled = threading.Event()
    threading.Thread(target=site.serve_forever, daemon=True).start()
    return site


def binding(root):
    # This subset needs only Linux PHP CLI with POSIX. No vendor, client, server or credentials.
    command = ['php', '-r', 'require "scripts/remote/binding.php"; '
               '$route = reserveClaudeRoute($argv[1], true); '
               '$lock = remoteBinding($argv[1], $argv[2], $argv[3] === "channel", $argv[4]);']

    def run(action, reason=None, thread='a', mode='tmux'):
        result = sp.run([*command, str(root), thread*64, mode, action], stdin=sp.DEVNULL,
                        capture_output=True, timeout=5, text=True)
        assert result.returncode == (2 if reason else 0), result.stderr
        if reason:
            assert reason in result.stderr, result.stderr

    path = root/'terminal.binding'
    run('verify', 'Use bind')
    run('check')
    assert not path.exists()
    run('bind')
    before = path.stat()
    run('bind')
    run('verify')
    run('start', 'differs', mode='channel')
    run('bind', 'differs', thread='b')
    assert path.stat().st_ino == before.st_ino and before.st_mode & 0o777 == 0o600
    with path.open() as stream:
        fcntl.flock(stream, fcntl.LOCK_EX)
        run('start', 'busy')
    os.link(path, root/'alias')
    run('verify', '0600')
    (root/'alias').unlink()
    direct = root/'.local/state/sohub/claude'
    owner = os.open(direct, os.O_RDONLY | os.O_DIRECTORY)
    try:
        fcntl.flock(owner, fcntl.LOCK_EX)
        run('start', 'Contact transfer')
    finally:
        os.close(owner)
    (direct/'keys.json').touch()
    run('start', 'Contact transfer')
    assert path.read_text() == 'tmux '+'a'*64+'\n'


def installation(root):
    # Verify the installer arguments with an offline Composer stand-in.
    stub = root/'composer'
    stub.write_text('#!/bin/sh\n# @author Florent HAZARD <f.hazard@sowapps.com>\n'
                    'test "$COMPOSER_DISABLE_NETWORK" = 1 && test "$COMPOSER_HOME" = "$HOME/composer" && '
                    'test -z "$SOHUB_FORGE_AUTH_FILE$COMPOSER_AUTH$COMPOSER_VENDOR_DIR" && '
                    'test "$*" = "install --no-dev --no-plugins --no-scripts --no-interaction --no-progress"\n')
    stub.chmod(0o700)
    env = dict(os.environ, PATH=str(root)+os.pathsep+os.environ['PATH'], COMPOSER_DISABLE_NETWORK='1',
               SOHUB_FORGE_AUTH_FILE=str(root/'absent'), COMPOSER_AUTH='ignored', COMPOSER_VENDOR_DIR=str(root))
    sp.run(['bash','scripts/remote/wsl.sh','capabilities'], env=env, check=True, timeout=5)
    ledger = root/'state'/'delivery'
    install = ['bash', 'scripts/remote/install.sh', str(ledger)]
    for command in [install, install, ['php', 'scripts/remote/link.php', 'doctor', str(ledger)]]:
        result = sp.run(command, env=env, input=HOST, capture_output=True, timeout=8, text=True)
        assert result.returncode == 0 and 'No connection attempted' in result.stdout, result.stderr
        assert HOST not in result.stdout + result.stderr and not list(ledger.iterdir())
    alias = root/'alias'
    alias.symlink_to(ledger)
    assert sp.run([*install[:-1], str(alias)], env=env, capture_output=True).returncode == 2
    ledger.chmod(0o755)
    assert sp.run(install, env=env, capture_output=True).returncode == 2
    assert ledger.stat().st_mode & 0o777 == 0o755

    private = root/'wsl'
    def wsl(action, reason=None):
        result = sp.run(['bash', 'scripts/remote/wsl.sh', action, str(private)],
                        env=env, input=HOST, capture_output=True, timeout=8, text=True)
        assert HOST not in result.stdout + result.stderr and 'Basic dXNlcjpmaXh0dXJl' not in result.stderr
        if reason:
            assert result.returncode == 2 and reason in result.stderr, result.stderr
        else:
            assert result.returncode == 0 and 'No connection attempted' in result.stdout, result.stderr

    wsl('install')
    wsl('install')
    marker = private/'delivery'/'marker'
    marker.write_text('retained')
    wsl('update')
    assert marker.read_text() == 'retained'
    marker.unlink()
    wsl('doctor')
    wsl('check', 'target.json')
    target = private/'target.json'
    target.touch(mode=0o600)
    selection = dict(client='codex', binary='/missing', socket='/missing/socket', pane='%0',
                     log='/missing/log', name='WSL Codex', until='2020-01-01T00:00:00Z')
    target.write_text(json.dumps(dict(selection, origin='https://invalid.example')))
    wsl('check', 'target.json')
    target.write_text(json.dumps(selection))
    target.chmod(0o644)
    wsl('check', '0600')
    target.chmod(0o600)
    wsl('check', 'private Forge')
    auth = private/'forge-auth'
    auth.touch(mode=0o600)
    auth.write_text('Basic dXNlcjpmaXh0dXJl')
    wsl('check', 'expiry')  # Fixed Forge route, no host file or network required.
    wsl('start', 'host credential')
    host = private/'host'
    host.symlink_to(auth)
    wsl('start', 'host credential')
    host.unlink()
    host.touch(mode=0o600)
    host.write_text(HOST)
    wsl('start', 'expiry')
    assert not list((private/'delivery').iterdir())
    private.chmod(0o755)
    wsl('install', '0700')
    assert private.stat().st_mode & 0o777 == 0o755


def selection(root, args, env, replacement=None):
    state = root/'local-binding'
    state.mkdir(mode=0o700, exist_ok=True)
    (state/'delivery').mkdir(mode=0o700, exist_ok=True)
    target = state/'target.json'
    target.touch(mode=0o600)
    _, client, binary, socket, pane, log, _, name, until = args
    target.write_text(json.dumps(dict(client=client, binary=binary, socket=socket, pane=pane,
                                      log=log, name=name, until=until)))
    for action in ('bind','verify'):
        result = sp.run(['bash','scripts/remote/wsl.sh',action,str(state)], env=env, stdin=sp.DEVNULL,
                        text=True, capture_output=True, timeout=8)
        if replacement:
            assert result.returncode == 2 and 'differs' in result.stderr, result.stderr
        else:
            assert result.returncode == 0 and 'tmux input only' in result.stdout, result.stderr
    key = hashlib.sha256(f'sohub.thread.v1/{client}/{Path(log).stem[-36:]}'.encode()).hexdigest()
    assert (state/'terminal.binding').read_text() == 'tmux '+(replacement or key)+'\n'
    return key


def wait_for_fixture(tmux, pane, binary, log):
    """Wait for the simulated client only. Never repeat a registration or input."""
    deadline = time.monotonic() + 10
    while time.monotonic() < deadline:
        status = sp.run([*tmux, 'display-message', '-p', '-t', pane,
                         '#{pane_id} #{pane_dead} #{pane_pid}'], capture_output=True, text=True, timeout=2)
        fields = status.stdout.split()
        assert status.returncode == 0 and len(fields) == 3 and fields[:2] == [pane, '0'], 'Fixture pane lost'
        if log.exists() and Path('/proc', fields[2], 'exe').resolve() == binary.resolve():
            return
        time.sleep(.08)
    raise AssertionError('Fixture client did not open its log on the assigned pane within 10 seconds')


def exercise(root, hub, mcp):
    # The kernel records the direct executable name and the process owns one open rollout.
    binary = root / 'codex'
    binary.symlink_to(sys.executable)
    log = root / ('rollout-local-' + str(uuid.uuid4()) + '.jsonl')
    tmux = ['tmux', '-S', str(root / 'tmux')]
    pane = sp.check_output([*tmux, '-f', '/dev/null', 'new-session', '-dP', '-F', '#{pane_id}',
                            str(binary), '-IB', '-c',
                            'import sys,time; f=open(sys.argv[1],"w"); time.sleep(60)', str(log)], text=True).strip()
    try:
        wait_for_fixture(tmux, pane, binary, log)
        ledger = root / 'ledger'
        ledger.mkdir(mode=0o700)
        key = root / 'host'
        key.touch(mode=0o600)
        key.write_text(HOST + '\n')
        until = time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime(time.time()+180))
        base = ['php', '-d', 'openssl.cafile=' + str(root / 'cert'), 'scripts/remote/link.php']
        args = ['https', 'codex', str(binary), tmux[-1], pane, str(log), str(ledger), 'Local', until]
        env = {k: v for k, v in os.environ.items() if not k.startswith('SOHUB_')}
        env.update(SOHUB_ORIGIN=hub.origin, SOHUB_MCP_ORIGIN=mcp.origin, SOHUB_FORGE_LOOPBACK='1',
                   SOHUB_RECOVERY_FD='9', SOHUB_DRIVER_HANDOVER='1', SOHUB_SESSION_IMAGES='1')

        def check(reason=None, params=args, settings=env, action='check'):
            with key.open() as secret:
                result = sp.run([*base, action, *params], env=settings, stdin=secret,
                                capture_output=True, timeout=12, text=True)
                assert secret.tell() == 0
            assert HOST not in result.stdout + result.stderr and SESSION not in result.stdout + result.stderr
            if reason:
                assert result.returncode == 2 and reason in result.stderr, result.stderr
            else:
                assert result.returncode == 0 and 'No registration attempted' in result.stdout, result.stderr

        thread = selection(root, args, env)
        check()
        check('client mode', params=['https', 'codex-bash', *args[2:]])
        check('HTTPS origins', settings=dict(env, SOHUB_ORIGIN='http://127.0.0.1'))
        check('Usage', params=['loopback', *args[1:]])
        check('SOHUB_FORGE_AUTH_FILE', params=['forge', *args[1:]])
        check('forge mode', settings=dict(env, SOHUB_ORIGIN='https://sohub.forge.sowapps.com'))
        check('private Forge', params=['forge', *args[1:]], settings=dict(env, SOHUB_FORGE_AUTH_FILE=str(key)))
        check('JSONL', params=[*args[:5], str(key), *args[6:]])
        check('expiry', params=[*args[:-1], '2020-01-01T00:00:00Z'])
        check('Only a standalone Claude', settings=dict(env, SOHUB_CLAUDE_CHANNEL='1'))
        check('sharing', settings=dict(env, SOHUB_SESSION_OUTBOUND='1'))
        ledger.chmod(0o755)
        check('0700')
        ledger.chmod(0o700)
        key.chmod(0o644)
        check('host credential', action='start')
        key.chmod(0o600)
        mcp.redirect = True
        check('MCP')
        mcp.redirect = False
        # A pane can change while a challenge is in flight.
        mcp.on_probe = lambda: sp.run([*tmux, 'copy-mode', '-t', pane], check=True)
        check('changed during')
        mcp.on_probe = None
        sp.run([*tmux, 'send-keys', '-t', pane, '-X', 'cancel'], check=True)
        assert not hub.writes and not hub.polled.is_set() and not list(ledger.iterdir())
        hub.faults = ['disconnect', 503]
        with key.open() as secret:
            link = sp.Popen([*base, 'start', *args], env=env, stdin=secret,
                            stdout=sp.PIPE, stderr=sp.PIPE, text=True)
        try:
            assert hub.polled.wait(6), 'No authenticated poll'
            check('competing links')
        finally:
            link.send_signal(signal.SIGHUP)
            out, err = link.communicate(timeout=6)
        assert HOST not in out + err and SESSION not in out + err
        assert link.returncode == 0 and 'Session registered.' in out, err
        assert not hub.faults and err.count('Connection interrupted.') == err.count('Connection restored.') == 1
        registration, retirement = hub.writes
        assert registration['thread_key'] == thread
        assert set(registration) == {'instance', 'name', 'valid_until', 'thread_key'}
        assert retirement == dict(contact_point_id=CONTACT, instance=registration['instance'])
        hub.polled.clear()
        child_log = root / ('rollout-local-' + str(uuid.uuid4()) + '.jsonl')
        child = sp.check_output([*tmux, 'new-window', '-dP', '-F', '#{pane_id}',
                                 '/bin/bash', '--noprofile', '--norc', '-m', '-c', '"$@"; :', 'bash',
                                 str(binary), '-IB', '-c',
                                 'import sys,time; f=open(sys.argv[1],"w"); time.sleep(60)',
                                 str(child_log)], text=True).strip()
        for _ in range(100):
            if child_log.exists():
                break
            time.sleep(.02)
        assert child_log.exists()
        selected = ['https', 'codex-bash', str(binary), tmux[-1], child, str(child_log), *args[6:]]
        selection(root, selected, env, thread)
        check('client mode', params=['https', 'codex', *selected[2:]],
              settings=dict(env, SOHUB_CODEX_BASH_CHILD='1'))
        check(params=selected)
        with key.open() as secret:
            link = sp.Popen([*base, 'start', *selected], env=env, stdin=secret,
                            stdout=sp.PIPE, stderr=sp.PIPE, text=True)
        try:
            assert hub.polled.wait(6), 'Bash child did not poll'
            check('competing links', params=selected)
        finally:
            link.send_signal(signal.SIGHUP)
            out, err = link.communicate(timeout=6)
        assert link.returncode == 0 and 'Session registered.' in out, err
        assert HOST not in out + err and SESSION not in out + err
        assert hub.writes[-1] == dict(contact_point_id=CONTACT, instance=hub.writes[-2]['instance'])
        hub.polled.clear()
        for lost in [False, True]:
            hub.lose_registration = lost
            hub.faults = [] if lost else [403]
            prior = len(hub.writes)
            with key.open() as secret:
                result = sp.run([*base, 'start', *args], env=env, stdin=secret,
                                capture_output=True, timeout=8, text=True)
            assert result.returncode == 1 and 'Link stopped.' in result.stderr
            assert HOST not in result.stdout + result.stderr and SESSION not in result.stdout + result.stderr
            assert not hub.faults and not hub.polled.is_set() and 'Retrying' not in result.stderr
            assert len(hub.writes) == prior + (1 if lost else 2)
        hub.lose_registration = False
        # A network interruption cannot transfer the session to a replacement transcript.
        original = root/'original'
        hub.faults = [lambda: log.rename(original)]
        try:
            with key.open() as secret:
                result = sp.run([*base, 'start', *args], env=env, stdin=secret,
                                capture_output=True, timeout=8, text=True)
            assert result.returncode == 1 and 'Connection interrupted.' in result.stderr
            assert not hub.polled.is_set() and 'Connection restored.' not in result.stderr
        finally:
            if original.exists():
                original.rename(log)
        # Expiration during backoff cannot renew a lease or send another poll.
        hub.faults = [503] * 4
        prior = len(hub.writes)
        expires = time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime(time.time()+2))
        with key.open() as secret:
            result = sp.run([*base, 'start', *args[:-1], expires], env=env, stdin=secret,
                            capture_output=True, timeout=8, text=True)
        assert result.returncode == 1 and 'Connection interrupted.' in result.stderr
        assert 0 < len(hub.faults) < 4 and len(hub.writes) == prior + 1 and not hub.polled.is_set()
        hub.faults.clear()
        explicit = dict(env, SOHUB_SESSION_SHARING='1', SOHUB_SESSION_OUTBOUND='1')
        with key.open() as secret:
            link = sp.Popen([*base, 'start', *args], env=explicit, stdin=secret,
                            stdout=sp.PIPE, stderr=sp.PIPE, text=True)
        route = ledger/(CONTACT+'.sock.route')
        try:
            assert hub.polled.wait(6) and route.exists()
            data = json.loads(route.read_text())
            assert HOST not in route.read_text() and SESSION not in route.read_text()
            agent = runpy.run_path('scripts/dev/agent.py')
            pid = data['pid']
            caller = agent['resolve'].__globals__
            # The synthetic foreground program owns the log, but its executable is Python.
            with patch.dict(caller, parents=lambda:{pid}, nearest_client=lambda:pid), patch.dict(
                    os.environ, SOHUB_REMOTE_LEDGER=str(ledger), CODEX_THREAD_ID=data['thread']):
                assert agent['resolve']()[:3] == (ledger, CONTACT, 'codex')
                for changes in (dict(start='0'), dict(pid=1), dict(socket=[0,0]), dict(thread=str(uuid.uuid4()))):
                    route.write_text(json.dumps(dict(data, **changes)))
                    try:
                        agent['resolve']()
                    except ValueError:
                        continue
                    raise AssertionError('Accepted unrelated workstation process')
                route.write_text(json.dumps(data))
                route.write_text(json.dumps(dict(data, client='claude', channel=True)))
                assert agent['main'](['confirm', CONTACT, 'post', 'post']) == 0
                channel_receipt = ledger/('agent-'+CONTACT+'.json')
                assert json.loads(channel_receipt.read_text())['process'][4] is True
                channel_receipt.unlink()
                route.write_text(json.dumps(data))
                with patch.dict(caller, nearest_client=lambda:pid+1):
                    try:
                        agent['resolve']()
                    except ValueError:
                        pass
                    else:
                        raise AssertionError('Nested agent inherited the route')
        finally:
            link.terminate()
            out, err = link.communicate(timeout=6)
        assert link.returncode == 0 and not route.exists(), err
    finally:
        sp.run([*tmux, 'kill-server'], check=True)


def synthetic_client(log, ledger):
    # A direct client process with a local session record and a child stdio server.
    root = log.parents[2]
    pid = os.getpid()
    record = dict(sessionId=log.stem, pid=pid, procStart=Path('/proc/self/stat').read_text().split()[21])
    (root/'sessions'/f'{pid}.json').write_text(json.dumps(record))
    if ledger is None:
        log.touch()
        time.sleep(60)
        return
    with sp.Popen(['python3', '-IB', str(Path('scripts/dev/channel.py').resolve())],
                  env=dict(os.environ, SOHUB_REMOTE_LEDGER=str(ledger)),
                  stdin=sp.PIPE, stdout=sp.PIPE, text=True) as server:
        def call(method, params, number=None):
            data = dict(jsonrpc='2.0', method=method, params=params)
            if number is not None:
                data['id'] = number
            print(json.dumps(data), file=server.stdin, flush=True)
            if number is not None:
                return json.loads(server.stdout.readline())['result']
        call('initialize', {}, 1)
        call('notifications/initialized', {})
        log.touch()
        for _ in range(250):
            sockets = list(ledger.glob('*.chan'))
            if sockets:
                break
            time.sleep(.04)
        contact = sockets[0].stem
        info = call('tools/call', dict(name='sohub_status', arguments={}), 2)
        assert not info['isError'] and 'explicit linked reply' in info['content'][0]['text']
        for number, final in enumerate(['automatic', 'post'], 3):
            result = call('tools/call', dict(name='sohub_route', arguments=dict(contact=contact, final=final)), number)
            assert result['isError'] == (final == 'automatic')
        print('esc to interrupt', flush=True)
        (root/'paired').touch()
        event = json.loads(server.stdout.readline())
        assert event['method'] == 'notifications/claude/channel'
        assert event['params']['content'] == 'Test mobile'
        message = event['params']['meta']['message']
        args = dict(contact=contact, request=str(uuid.uuid4()), message='Test return', reply=message,
                    expires_at=time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime(time.time()+90)))
        result = call('tools/call', dict(name='sohub_post', arguments=args), 5)
        assert not result['isError']
        (root/'event').write_text(message)
        for _ in range(300):
            if not (ledger/(contact+'.sock.route')).exists():
                break
            time.sleep(.04)
        server.stdin.close()


def channel_exercise(base, hub, mcp, lose_dispatch=False, terminal=False):
    # Copy the test interpreter so the real ancestry check sees a distinct executable.
    root = base/('terminal' if terminal else 'lost' if lose_dispatch else 'normal')
    root.mkdir(mode=0o700)
    hub.lose_dispatch = lose_dispatch
    hub.faults = [] if lose_dispatch else ['disconnect',503]
    hub.polled.clear()
    prior = len(hub.writes)
    hub.root = root
    hub.message = str(uuid.uuid4())
    hub.evidence = None
    binary = root/'claude'
    shutil.copyfile(sys.executable, binary)
    binary.chmod(0o700)
    log = root/'projects'/'test'/(str(uuid.uuid4())+'.jsonl')
    log.parent.mkdir(parents=True)
    (root/'sessions').mkdir()
    ledger = root/'standalone'
    ledger.mkdir(mode=0o700)
    tmux = ['tmux','-S',str(root/'channel-tmux')]
    pane = sp.check_output([*tmux,'-f','/dev/null','new-session','-dP','-F','#{pane_id}',
                            str(binary),'-IB',str(Path(__file__).resolve()),'--client',str(log),
                            *([] if terminal else [str(ledger)])],
                           text=True).strip()
    try:
        wait_for_fixture(tmux, pane, binary, log)
        env = {k:v for k,v in os.environ.items() if not k.startswith('SOHUB_')}
        env.update(HOME=str(root), SOHUB_ORIGIN=hub.origin, SOHUB_MCP_ORIGIN=mcp.origin)
        if not terminal:
            env.update(SOHUB_CLAUDE_CHANNEL='1', SOHUB_SESSION_SHARING='1',
                       SOHUB_SESSION_OUTBOUND='1', SOHUB_SESSION_STEERING='1')
        until = time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime(time.time()+180))
        command = ['php','-d','openssl.cafile='+str(base/'cert'),'scripts/remote/link.php','start','https',
                   'claude',str(binary),tmux[-1],pane,str(log),str(ledger),'Local',until]
        if terminal:
            thread = selection(root, command[-9:], env)
        with (base/'host').open() as key:
            link = sp.Popen(command, env=env, stdin=key, stdout=sp.PIPE, stderr=sp.PIPE, text=True)
        try:
            for _ in range(400):
                if terminal and hub.polled.is_set():
                    break
                if link.poll() is not None or ((root/'event').is_file() and hub.evidence):
                    break
                time.sleep(.05)
        finally:
            link.terminate()
            out, err = link.communicate(timeout=6)
        assert HOST not in out + err and SESSION not in out + err and not list(ledger.glob('*.sock.route'))
        if terminal:
            assert link.returncode == 0 and hub.polled.is_set() and not hub.faults, err
            assert err.count('Connection interrupted.') == err.count('Connection restored.') == 1
            registration, retirement = hub.writes[prior:]
            assert registration['thread_key'] == thread
            assert retirement == dict(contact_point_id=CONTACT, instance=registration['instance'])
            assert not (root/'paired').exists() and not mcp.writes
            return
        assert (root/'paired').is_file(), err
        assert sum('thread_key' in write for write in hub.writes[prior:]) == 1
        assert sum(set(write) == {'delivery_id','instance'} for write in hub.writes[prior:]) == 1
        if lose_dispatch:
            assert link.returncode == 1 and 'Link stopped.' in err and 'Retrying' not in err
            assert hub.evidence is None and not mcp.writes and not (root/'event').exists()
            return
        assert link.returncode == 0 and 'Connection restored.' in err, err
        assert hub.evidence == 'transmitted' and (root/'event').read_text() == hub.message, hub.evidence
        assert mcp.writes == [dict(in_reply_to=hub.message, content=dict(type='text', version=1, text='Test return'))]
    finally:
        sp.run([*tmux,'kill-server'], stderr=sp.DEVNULL)


def test_remote():
    with tempfile.TemporaryDirectory() as work:
        binding(Path(work).resolve())
    with tempfile.TemporaryDirectory() as work:
        root = Path(work).resolve()
        installation(root)
        sp.run(['php', 'tests/remote-auth.php', str(root)], check=True)
        sp.run(['openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '1',
                '-keyout', str(root / 'key'), '-out', str(root / 'cert'), '-subj', '/CN=localhost',
                '-addext', 'subjectAltName=IP:127.0.0.1'], check=True, stderr=sp.DEVNULL)
        tls = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        tls.load_cert_chain(root / 'cert', root / 'key')
        hub, mcp = serve(tls), serve(tls, True)
        try:
            exercise(root, hub, mcp)
            channel_exercise(root, hub, mcp, terminal=True)
            channel_exercise(root, hub, mcp, lose_dispatch=True)
            channel_exercise(root, hub, mcp)
        finally:
            for site in [hub, mcp]:
                site.shutdown()
                site.server_close()


if __name__ == '__main__':
    if sys.argv[1:2] == ['--binding']:
        with tempfile.TemporaryDirectory() as work:
            binding(Path(work).resolve())
        print('Local route and thread checks passed.')
        sys.exit()
    if sys.argv[1:2] == ['--client']:
        synthetic_client(Path(sys.argv[2]), Path(sys.argv[3]) if len(sys.argv) > 3 else None)
        sys.exit()
    test_remote()
    print('Remote connector checked. Installation, TLS probes, recovery, expiry, linked return and refusals passed.')
