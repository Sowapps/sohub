# @author Florent HAZARD <f.hazard@sowapps.com>
"""Standalone Linux link with an isolated tmux, a synthetic process and two local TLS sites."""
from http.server import BaseHTTPRequestHandler, HTTPServer
from pathlib import Path
import json
import runpy
import shutil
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
            challenge = 'Bearer resource_metadata="' + self.server.origin + '/.well-known/oauth-protected-resource/mcp"'
            return self.send(401, {}, {'WWW-Authenticate': challenge})
        if not self.server.mcp and self.path == POLL:
            if auth is None:
                return self.send(401, dict(error=dict(code='unauthenticated')))
            if auth == 'Bearer ' + HOST:
                waiting = getattr(self.server, 'pending', None)
                items = [waiting] if waiting and (self.server.root/'paired').exists() else []
                self.send(200, dict(result=dict(items=items)))
                self.server.polled.set()
                return
        self.send(403, {})

    def do_POST(self):
        if self.server.mcp and self.path == '/mcp' and self.headers.get('Authorization') == 'Bearer ' + SESSION:
            call = json.loads(self.rfile.read(int(self.headers['Content-Length'])))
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
    site.writes = []
    site.polled = threading.Event()
    threading.Thread(target=site.serve_forever, daemon=True).start()
    return site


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
        for _ in range(100):
            if log.exists():
                break
            time.sleep(.02)
        assert log.exists()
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

        check()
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
        assert not hub.writes and not hub.polled.is_set() and not list(ledger.iterdir())
        with key.open() as secret:
            link = sp.Popen([*base, 'start', *args], env=env, stdin=secret,
                            stdout=sp.PIPE, stderr=sp.PIPE, text=True)
        try:
            assert hub.polled.wait(6), 'No authenticated poll'
            check('competing links')
        finally:
            link.terminate()
            out, err = link.communicate(timeout=6)
        assert HOST not in out + err and SESSION not in out + err
        assert link.returncode == 0 and 'Session registered.' in out, err
        registration, retirement = hub.writes
        assert set(registration) == {'instance', 'name', 'valid_until', 'thread_key'}
        assert retirement == dict(contact_point_id=CONTACT, instance=registration['instance'])
        hub.polled.clear()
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


def channel_exercise(root, hub, mcp):
    # Copy the test interpreter so the real ancestry check sees a distinct executable.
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
                            str(binary),'-IB',str(Path(__file__).resolve()),'--client',str(log),str(ledger)],
                           text=True).strip()
    try:
        for _ in range(100):
            if log.exists():
                break
            time.sleep(.03)
        assert log.exists()
        env = {k:v for k,v in os.environ.items() if not k.startswith('SOHUB_')}
        env.update(SOHUB_ORIGIN=hub.origin, SOHUB_MCP_ORIGIN=mcp.origin, SOHUB_CLAUDE_CHANNEL='1',
                   SOHUB_SESSION_SHARING='1', SOHUB_SESSION_OUTBOUND='1', SOHUB_SESSION_STEERING='1')
        until = time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime(time.time()+180))
        command = ['php','-d','openssl.cafile='+str(root/'cert'),'scripts/remote/link.php','start','https',
                   'claude',str(binary),tmux[-1],pane,str(log),str(ledger),'Local',until]
        with (root/'host').open() as key:
            link = sp.Popen(command, env=env, stdin=key, stdout=sp.PIPE, stderr=sp.PIPE, text=True)
        try:
            for _ in range(400):
                if link.poll() is not None or ((root/'event').is_file() and hub.evidence):
                    break
                time.sleep(.05)
        finally:
            link.terminate()
            out, err = link.communicate(timeout=6)
        assert link.returncode == 0 and (root/'paired').is_file(), err
        assert hub.evidence == 'transmitted' and (root/'event').read_text() == hub.message, hub.evidence
        assert HOST not in out + err and not list(ledger.glob('*.sock.route'))
        assert mcp.writes == [dict(in_reply_to=hub.message, content=dict(type='text', version=1, text='Test return'))]
    finally:
        sp.run([*tmux,'kill-server'], stderr=sp.DEVNULL)


def test_remote():
    with tempfile.TemporaryDirectory() as work:
        root = Path(work).resolve()
        sp.run(['php', 'tests/remote-auth.php', str(root)], check=True)
        sp.run(['openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '1',
                '-keyout', str(root / 'key'), '-out', str(root / 'cert'), '-subj', '/CN=localhost',
                '-addext', 'subjectAltName=IP:127.0.0.1'], check=True, stderr=sp.DEVNULL)
        tls = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        tls.load_cert_chain(root / 'cert', root / 'key')
        hub, mcp = serve(tls), serve(tls, True)
        try:
            exercise(root, hub, mcp)
            channel_exercise(root, hub, mcp)
        finally:
            for site in [hub, mcp]:
                site.shutdown()
                site.server_close()


if __name__ == '__main__':
    if sys.argv[1:2] == ['--client']:
        synthetic_client(Path(sys.argv[2]), Path(sys.argv[3]))
        sys.exit()
    test_remote()
    print('Remote connector checked. TLS probes, registration, polling, channel delivery, linked return, retirement and refusals passed.')
