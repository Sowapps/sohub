# @author Florent HAZARD <f.hazard@sowapps.com>
"""Private service checks. Never open an Internet connection or load a real credential."""
from contextlib import ExitStack, nullcontext
import hashlib
import json
import os
import pty
import select
from pathlib import Path
import runpy
import socket
import sys
import tempfile
import time
import unittest
from unittest.mock import MagicMock, Mock, patch

service = runpy.run_path(str(Path(__file__).resolve().parents[1] / 'scripts/dev/assistant_service.py'))
module = service['supervise'].__globals__
KEY = 'sk-' + 'X' * 40
SECOND = 'sk-' + 'Y' * 40
# The only real child is this disposable program. Check descriptor delivery
# independently of the Python process that constructs its argument vector.
FAKE = b"""#!/usr/bin/python3 -IB
from pathlib import Path
import os, sys
assert sys.argv[1:3] == ['run','--control-plane.api-key']
assert sys.argv[3].startswith('file:/proc/self/fd/')
key = Path(sys.argv[3][5:]).read_text()
assert key == 'sk-' + 'X' * 40
assert key not in str(os.environ) + str(sys.argv)
assert os.environ['MCP_SERVER_URL'] == 'http://127.0.0.1:18101/mcp'
assert 'HTTPS_PROXY' not in os.environ
assert set(os.environ) <= {'PATH','HOME','TUNNEL_CLIENT_PROFILE_DIR','CONTROL_PLANE_TUNNEL_ID',
                           'MCP_SERVER_URL','MCP_OAUTH_DISCOVERY','HARPOON_ALLOW_PLAINTEXT_HTTP','LC_CTYPE'}
"""


class Service(unittest.TestCase):
    def setUp(self):
        stack = ExitStack()
        self.addCleanup(stack.close)
        root = Path(stack.enter_context(tempfile.TemporaryDirectory(dir='/tmp')))
        self.config, self.runtime = root / 'config', root / 'runtime'
        self.config.mkdir(0o700)
        self.runtime.mkdir(0o700)
        self.binary = self.config / 'tunnel-client'
        self.binary.write_bytes(FAKE)
        self.binary.chmod(0o700)
        self.https = MagicMock()
        stack.enter_context(patch.dict(module, CONFIG=self.config, RUNTIME=self.runtime,
                                      HTTPSConnection=self.https))
        self.now = int(time.time())
        self.grant = dict(client_id='12345678-1000-4000-abcd-000000000001',
                          callback='https://chatgpt.com/connector/oauth/example',
                          tunnel='tunnel_' + '0' * 32, workspace='12345678-1000-4000-abcd-000000000002',
                          binary_sha256=hashlib.sha256(FAKE).hexdigest(),
                          permissions=['tunnels.read', 'tunnels.use'], cost='no-paid-use-possible',
                          evidence='test-only', checked_at=self.now, expires_at=self.now + 3600)
        self.path = self.config / 'authorization.json'
        self.secret = self.config / 'credential.json'
        self.save = service['save']
        self.save(self.path, self.grant)
        self.response = self.https.return_value.getresponse.return_value.__enter__.return_value
        self.response.status = 200
        self.respond([self.grant['workspace']])

    def respond(self, workspaces):
        self.response.read.return_value = json.dumps(
            dict(id=self.grant['tunnel'], workspace_ids=workspaces)).encode()

    def provision(self, key=KEY):
        with patch.object(sys.stdin, 'isatty', return_value=True), \
                patch.object(sys.stderr, 'isatty', return_value=True), \
                patch('getpass.getpass', return_value=key) as prompt:
            service['provision']()
        self.assertEqual(prompt.call_args.kwargs['echo_char'], '*')

    def test_terminal_masks_typing_deletion_and_paste(self):
        # Exercise the real prompt with an isolated controlling terminal and fake grant.
        child, master = pty.fork()
        if not child:
            try:
                service['provision']()
            except BaseException:
                os._exit(1)
            os._exit(0)
        def through(end):
            output = b''
            while not output.endswith(end):
                self.assertTrue(select.select([master],[],[],3)[0])
                output += os.read(master,1024)
            return output
        try:
            through(b'> ')
            os.write(master,b'Q')
            self.assertEqual(through(b'*'),b'*')
            os.write(master,b'\x7f')
            self.assertEqual(through(b'\b \b'),b'\b \b')
            os.write(master,KEY.encode()+b'\n')
            self.assertEqual(through(b'\n').rstrip(b'\r\n'),b'*'*len(KEY))
            _, status = os.waitpid(child,0)
        except BaseException:
            os.close(master)
            os.waitpid(child,0)
            raise
        else:
            os.close(master)
        self.assertEqual(status,0)
        self.assertEqual(service['credential'](service['authorization']()),KEY)

    def test_denied_before_prompt_or_provider(self):
        for changed in (dict(cost='credit-limit'), dict(evidence=''), dict(expires_at=self.now + 1),
                        dict(checked_at=self.now + 600), dict(permissions=['tunnels.read', 'models']),
                        dict(callback='https://chatgpt.com.example/connector/oauth/example')):
            with self.subTest(changed=changed), patch('getpass.getpass') as prompt:
                self.save(self.path, dict(self.grant, **changed))
                self.assertEqual(service['supervise'](), 78)
                with self.assertRaises(service['Denied']):
                    service['provision']()
                prompt.assert_not_called()
        self.path.unlink()
        self.assertEqual(service['supervise'](), 78)
        self.https.assert_not_called()

    def test_atomic_rotation_and_binding(self):
        self.provision()
        grant = service['authorization']()
        self.assertEqual(service['credential'](grant), KEY)
        self.assertEqual(self.secret.stat().st_mode & 0o777, 0o600)
        for key in ('sk-admin' + 'x'*30, KEY + '*', 'invalid'):
            with self.assertRaises(service['Denied']):
                self.provision(key)
        self.assertEqual(service['credential'](grant), KEY)
        self.provision(SECOND)
        self.assertEqual(service['credential'](grant), SECOND)
        self.save(self.path, dict(self.grant, tunnel='tunnel_' + '1'*32))
        self.assertEqual(service['supervise'](), 78)
        self.https.assert_not_called()

    def test_unsafe_inputs_stop_locally(self):
        self.provision()
        for path in (self.path, self.secret, self.binary, self.config):
            original = path.stat().st_mode
            path.chmod(0o755)
            self.assertEqual(service['supervise'](), 78)
            path.chmod(original)
        self.binary.write_bytes(b'changed')
        self.assertEqual(service['supervise'](), 78)
        self.binary.write_bytes(FAKE)
        other = self.secret.rename(self.config / 'other')
        self.secret.symlink_to(other)
        self.assertEqual(service['supervise'](), 78)
        self.https.assert_not_called()

    def test_workspace_mismatch_and_provider_refusal(self):
        self.provision()
        with patch('subprocess.Popen') as spawn:
            for workspaces, reason in (([], 'workspace-missing'), (None, 'workspace-missing'),
                                       (['another'], 'workspace'), ([self.grant['workspace'], 'x'], 'workspace')):
                self.respond(workspaces)
                self.assertEqual(service['supervise'](), 78)
                self.assertEqual(service['status']()['reason'], reason)
            self.response.status = 403
            self.response.read.return_value = KEY.encode()
            self.assertEqual(service['supervise'](), 78)
            self.assertEqual(service['status']()['reason'], 'provider')
            self.assertNotIn(KEY, (self.runtime / 'status.json').read_text())
            spawn.assert_not_called()

    def test_only_pinned_child_receives_secret_descriptor(self):
        grant = service['authorization']()
        with ExitStack() as stack, self.binary.open('rb') as binary:
            child = service['start_tunnel'](stack, binary, self.runtime, grant, KEY)
            self.assertEqual(child.wait(timeout=3), 0)

    def test_restart_no_prompt_then_withdrawal(self):
        self.provision()
        relay = Mock()
        relay.stdout.readline.return_value = b'READY\n'
        relay.poll.return_value = None
        tunnel = Mock()
        tunnel.poll.side_effect = [None, None, 1, None]
        notify = Mock()
        events = []

        def observe(seconds):
            events.append(service['status']()['state'])
            if len(events) == 3:
                self.path.unlink()

        with patch.dict(module, worker=Mock(return_value=nullcontext(relay)),
                        start_tunnel=Mock(return_value=tunnel), ready=Mock(return_value=True), notify=notify), \
                patch('select.select', return_value=([relay.stdout], [], [])), \
                patch('time.sleep', side_effect=observe), patch('getpass.getpass') as prompt:
            self.assertEqual(service['supervise'](), 1)
            self.assertEqual(service['status']()['reason'], 'tunnel')
            self.assertEqual(service['supervise'](), 78)
            self.assertEqual(service['status']()['reason'], 'authorization')
            self.assertEqual(events, ['ready'] * 3)
            self.assertEqual([call.args[0] for call in notify.call_args_list],
                             [b'READY=1', b'WATCHDOG=1', b'READY=1'])
            prompt.assert_not_called()
        for call in self.https.return_value.request.call_args_list:
            self.assertEqual(call.args, ('GET', '/v1/tunnels/' + self.grant['tunnel']))

    def test_health_peer_and_status_freshness(self):
        peer = MagicMock()
        peer.getsockopt.return_value = service['struct'].pack('3i', 111, os.getuid(), 0)
        peer.recv.return_value = b'HTTP/1.1 200 '
        with patch.object(socket, 'socket', return_value=nullcontext(peer)):
            self.assertFalse(service['ready']('test', 222))
            self.assertTrue(service['ready']('test', 111))
            peer.recv.return_value = b'HTTP/1.1 503 '
            self.assertFalse(service['ready']('test', 111))
        for changed in (dict(at=self.now-8), dict(at=self.now+80), dict(state='offline'), dict(extra=KEY)):
            self.save(self.runtime / 'status.json', dict(service['report']('ready'), **changed))
            self.assertEqual(service['status']()['reason'], 'stale')

    def test_bridge_observer_wiring(self):
        fake = dict(service['BRIDGE'], Observations=Mock(), Loopback=MagicMock())
        grant = service['authorization']()
        with patch.dict(module, BRIDGE=fake), patch('builtins.print') as output:
            service['bridge'](grant.digest())
        fake['Observations'].assert_called_once_with(self.runtime / 'observations.json')
        client, observer = fake['Loopback'].call_args.args
        self.assertEqual((client.client_id, client.redirect_uri), (grant.client_id, grant.callback))
        self.assertIs(observer, fake['Observations'].return_value)
        output.assert_called_once_with('READY', flush=True)
        fake['Loopback'].return_value.__enter__.return_value.serve_forever.assert_called_once()


if __name__ == '__main__':
    unittest.main()
