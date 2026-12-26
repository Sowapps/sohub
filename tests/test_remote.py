# @author Florent HAZARD <f.hazard@sowapps.com>
"""Standalone Linux link with an isolated tmux, a synthetic process and two local TLS sites."""
from http.server import BaseHTTPRequestHandler, HTTPServer
from pathlib import Path
import json
import runpy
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
                self.send(200, dict(result=dict(items=[])))
                self.server.polled.set()
                return
        self.send(403, {})

    def do_POST(self):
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
        finally:
            for site in [hub, mcp]:
                site.shutdown()
                site.server_close()


if __name__ == '__main__':
    test_remote()
    print('Remote connector checked. Anonymous TLS probes, registration, polling, retirement and refusals passed.')
