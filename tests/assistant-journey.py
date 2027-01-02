# @author Florent HAZARD <f.hazard@sowapps.com>
"""Exercise the private bridge against the PHP handlers on SOHUB_TEST_DSN.

Run as part of scripts/dev/checks.sh foxie-api. No listening socket or provider.
"""

from contextlib import contextmanager
from http.client import HTTPResponse, RemoteDisconnected
from importlib.util import module_from_spec, spec_from_file_location
from io import BytesIO
import json
from pathlib import Path
import socket
import subprocess
from types import SimpleNamespace
import unittest
from unittest.mock import patch
from urllib.parse import urlencode
from uuid import uuid4

ROOT = Path(__file__).resolve().parents[1]
spec = spec_from_file_location('assistant_tunnel', ROOT / 'scripts/dev/assistant_tunnel.py')
bridge = module_from_spec(spec)
spec.loader.exec_module(bridge)
PROTOCOL = '2026-07-28'
PERSONAL = ['Send', 'History', 'Message', 'Inbox', 'Receive']


@contextmanager
def fixture():
    command = ['php', '-d', 'display_errors=stderr', '-d', 'zend.exception_ignore_args=1',
               'tests/access.php', '--assistant-journey']
    with subprocess.Popen(command, cwd=ROOT, stdin=subprocess.PIPE, stdout=subprocess.PIPE, text=True) as php:
        def exchange(payload):
            php.stdin.write(json.dumps(payload) + '\n')
            php.stdin.flush()
            line = php.stdout.readline()
            if not line:
                raise RuntimeError('PHP fixture stopped unexpectedly')
            return json.loads(line)

        try:
            yield exchange
        finally:
            php.stdin.close()
    if php.returncode:
        raise RuntimeError('PHP fixture failed')


class AssistantJourney(unittest.TestCase):
    def setUp(self):
        self.exchange = self.enterContext(fixture())
        self.settings = self.exchange([bridge.RESOURCE, bridge.ISSUER])
        self.client = bridge.Client(self.settings['client_id'], self.settings['redirect_uri'])
        self.names = self.settings['tools']
        self.assertEqual(bridge.PERSONAL, {self.names[op] for op in PERSONAL})
        # The real bridge validates the full upstream response. Replace only
        # its network hop, including after an intentional post-commit failure.
        self.backend = self.enterContext(patch.object(bridge, 'HTTPConnection')).return_value
        self.backend.request.side_effect = self.forward
        self.lose_response = False

    def forward(self, method, path, body, headers):
        self.assertEqual(method, 'POST')
        self.assertEqual(headers['Host'], bridge.probe['MCP' if path == '/mcp' else 'ACCOUNT'])
        self.assertEqual(headers['X-Forwarded-Proto'], 'https')
        self.assertNotIn('X-Forwarded-Extra', headers)
        if path == '/mcp':
            self.assertEqual(headers['X-SoHub-Assistant-Client'], self.client.client_id)
        status, mime, content = self.exchange(dict(action='post', path=path, headers=headers, body=body.decode()))
        if self.lose_response:
            self.lose_response = False
            self.assertEqual(status, 200)
            self.assertFalse(json.loads(content)['result']['isError'])
            raise RemoteDisconnected()
        data = content.encode()
        head = (f'HTTP/1.1 {status} Received\r\nContent-Type: {mime}\r\n'
                f'Content-Length: {len(data)}\r\n\r\n')
        response = HTTPResponse(SimpleNamespace(makefile=lambda _: BytesIO(head.encode() + data)))
        response.begin()
        self.backend.getresponse.return_value = response

    def request(self, path, headers=None, data=b'', expected=200):
        method = 'POST' if data else 'GET'
        lines = [f'{method} {path} HTTP/1.1', f'Host: {bridge.HOST}', f'Content-Length: {len(data)}']
        lines.extend(f'{name}: {value}' for name, value in (headers or {}).items())
        left, right = socket.socketpair()
        with left, right:
            left.settimeout(3)
            left.sendall(('\r\n'.join(lines) + '\r\n\r\n').encode() + data)
            left.shutdown(socket.SHUT_WR)
            bridge.Bridge(right, ('127.0.0.1', 1234), SimpleNamespace(client=self.client))
            right.close()
            with HTTPResponse(left) as result:
                result.begin()
                self.assertEqual(result.status, expected, path)
                return json.loads(result.read() or b'{}')

    def form(self, path, expected=200, **fields):
        data = urlencode(dict(client_id=self.client.client_id, **fields)).encode()
        return self.request(path, {'Content-Type': bridge.FORM}, data, expected)

    def consent(self, groups):
        code = self.exchange(dict(action='consent', groups=groups))
        return self.form('/token', grant_type='authorization_code', redirect_uri=self.client.redirect_uri,
                         code=code, code_verifier=self.settings['verifier'], resource=bridge.RESOURCE, scope='mcp')

    def refresh(self, tokens, expected=200):
        return self.form('/token', expected, grant_type='refresh_token', refresh_token=tokens['refresh_token'],
                         resource=bridge.RESOURCE, scope='mcp')

    def rpc(self, tokens, method, tool=None, arguments=None, expected=200):
        headers = {'Authorization': 'Bearer ' + tokens['access_token'], 'Mcp-Method': method,
                   'MCP-Protocol-Version': PROTOCOL, 'Content-Type': bridge.JSON,
                   'Accept': 'application/json, text/event-stream'}
        params = {'_meta': {'io.modelcontextprotocol/protocolVersion': PROTOCOL,
                            'io.modelcontextprotocol/clientCapabilities': {}}}
        if method == 'tools/list':
            headers['X-Forwarded-Extra'] = 'discard'
        if tool:
            headers['Mcp-Name'] = self.names[tool]
            params.update(name=self.names[tool], arguments=arguments or {})
        data = json.dumps(dict(jsonrpc='2.0', id=1, method=method, params=params)).encode()
        response = self.request('/mcp', headers, data, expected)
        if expected != 200:
            return response
        self.assertEqual(response['id'], 1)
        return response['result']

    def call(self, tokens, tool, arguments=None, error=None):
        result = self.rpc(tokens, 'tools/call', tool, arguments)
        self.assertEqual(result['isError'], error is not None, tool)
        if error:
            payload = json.loads(result['content'][0]['text'])
            self.assertEqual(payload['error']['code'], error)
            if error in ('forbidden','not_found'):
                advice = payload['error']
                self.assertEqual(advice['reason'], 'unknown' if error == 'not_found' else 'permission_required')
                self.assertTrue(advice['owner'] and advice['remedy'])
            return
        return result['structuredContent']['result']

    def write(self, **fields):
        return dict(request_id=str(uuid4()), expires_at=self.settings['until'], input=fields)

    def catalogue(self, tokens, peer_access):
        tools = self.rpc(tokens, 'tools/list')['tools']
        self.assertCountEqual([tool['name'] for tool in tools], self.names.values())
        self.assertCountEqual(self.names.values(), bridge.STABLE)
        items = self.call(tokens, 'Features', {'feature': 'agents'})['items']
        self.assertEqual(items[0]['status'], 'available' if peer_access else 'unavailable')
        self.assertTrue(all(right['allowed'] == peer_access for right in items[0]['access']))

    def discover(self):
        metadata = self.request(bridge.METADATA)
        self.assertEqual(metadata['resource'], bridge.RESOURCE)
        self.assertEqual(metadata['authorization_servers'], [bridge.LOCAL])
        discovery = self.request(bridge.DISCOVERY)
        self.assertEqual(discovery['issuer'], bridge.ISSUER)
        self.assertEqual(discovery['token_endpoint'], bridge.LOCAL + '/token')
        self.assertEqual(discovery['authorization_endpoint'], bridge.ISSUER + '/authorize')
        self.assertEqual(discovery['revocation_endpoint'], bridge.LOCAL + '/revoke')

    def personal_access(self, tokens):
        self.assertIn('tools', self.rpc(tokens, 'server/discover')['capabilities'])
        self.catalogue(tokens, False)
        self.call(tokens, 'Peers', error='forbidden')
        foreign = self.settings['foreign']
        self.call(tokens, 'Message', dict(message_id=self.settings['foreign_message']), error='not_found')
        self.assertEqual(self.call(tokens, 'History', dict(contact_point_id=foreign))['items'], [])
        outside = self.write(target=dict(kind='contact_point', id=foreign),
                             content=dict(type='text', version=1, text='Forbidden'))
        self.call(tokens, 'Send', outside, error='not_found')

    def acknowledge(self, tokens):
        parent = self.exchange(dict(action='phone-send', text='Sample question'))
        item, = self.call(tokens, 'Inbox', dict(scope='all'))['items']
        self.assertEqual(item['message_id'], parent)
        receipt = self.write(delivery_id=item['id'])
        receipt['expected_revision'] = item['revision']
        self.assertEqual(self.call(tokens, 'Receive', receipt)['id'], item['id'])
        self.assertEqual(self.call(tokens, 'Inbox', dict(scope='all'))['items'], [])
        original = self.call(tokens, 'Message', dict(message_id=parent))
        self.assertEqual(original['content']['text'], 'Sample question')
        return parent

    def recover_reply(self, tokens, parent):
        answer = self.write(content=dict(type='text', version=1, text='Sample answer'), in_reply_to=parent)
        self.lose_response = True
        attempts = self.backend.request.call_count
        self.rpc(tokens, 'tools/call', 'Send', answer, expected=502)
        self.assertEqual(self.backend.request.call_count, attempts + 1, 'No automatic retry')
        rotated = self.refresh(tokens)
        for key in ('access_token', 'refresh_token'):
            self.assertTrue(rotated[key] != tokens[key], 'Expected token rotation')
        lookup = dict(original_request_id=answer['request_id'])
        saved = self.call(rotated, 'Message', lookup)
        self.assertEqual(saved['in_reply_to'], parent)
        replay = self.call(rotated, 'Send', answer)
        self.assertEqual(replay['id'], saved['id'])
        answer['input']['content']['text'] = 'Changed answer'
        self.call(rotated, 'Send', answer, error='request_conflict')
        self.check_phone_receipt(saved['id'], parent)
        first = self.call(rotated, 'History', dict(limit=1))
        second = self.call(rotated, 'History', dict(limit=1, cursor=first['next_cursor']))
        self.assertEqual([item['id'] for item in first['items']], [saved['id']])
        self.assertEqual([item['id'] for item in second['items']], [parent])
        self.assertNotIn('next_cursor', second)
        return rotated

    def check_phone_receipt(self, message_id, parent):
        def history():
            entry, = self.exchange(dict(action='phone-history', message_id=message_id))
            self.assertEqual(entry['id'], message_id)
            self.assertEqual(entry['in_reply_to'], parent)
            return entry

        pending, = self.exchange(dict(action='phone-inbox'))
        self.assertEqual(pending['message_id'], message_id)
        self.assertEqual(pending['text'], 'Sample answer')
        # A lookup is neither a receipt nor evidence of display.
        self.assertEqual(history()['deliveries'][0]['state'], 'recorded')
        revision = pending['revision']

        def confirm(presentation, expected_revision, status=200):
            result = self.exchange(dict(action='phone-receive', delivery_id=pending['id'],
                                        presentation=presentation, revision=expected_revision, expected_status=status))
            if status == 200:
                self.assertEqual(result['id'], pending['id'])

        confirm('opened', revision, 404)
        confirm('deferred', revision)
        self.assertEqual(self.exchange(dict(action='phone-inbox')), [])
        deferred = history()
        self.assertEqual(deferred['deliveries'][0]['state'], 'received')
        self.assertEqual(deferred['content']['text'], pending['text'])
        self.assertTrue(deferred['unopened'])
        current = deferred['deliveries'][0]['revision']
        self.assertGreater(current, revision)
        confirm('opened', revision, 404)
        self.assertTrue(history()['unopened'])
        confirm('opened', current)
        self.assertFalse(history().get('unopened', False))
        confirm('opened', current, 404)

    def peer_dialogue(self, tokens):
        self.catalogue(tokens, True)
        peer, = self.call(tokens, 'Peers')['items']
        self.assertEqual(peer['peer_id'], self.settings['peer'])
        thread = dict(dialogue_id=peer['id'])
        note = self.call(tokens, 'PeerSend', self.write(**thread, text='Peer only'))
        seen, = self.call(tokens, 'Peers', thread)['messages']
        self.assertEqual(seen['id'], note['id'])
        self.assertEqual(seen['text'], 'Peer only')
        self.assertEqual(self.call(tokens, 'History')['items'], [])

    def revoke(self, tokens):
        self.form('/revoke', token=tokens['refresh_token'])
        self.rpc(tokens, 'tools/list', expected=401)
        self.assertEqual(self.refresh(tokens, expected=400), {'error': 'invalid_grant'})

    def test_journey(self):
        self.discover()
        personal = self.consent(['chat'])
        self.personal_access(personal)
        parent = self.acknowledge(personal)
        rotated = self.recover_reply(personal, parent)
        self.revoke(rotated)
        paired = self.consent(['chat', 'peer'])
        self.peer_dialogue(paired)
        self.rpc(rotated, 'tools/list', expected=401)
        self.revoke(paired)


if __name__ == '__main__':
    unittest.main()
