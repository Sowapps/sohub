# @author Florent HAZARD <f.hazard@sowapps.com>
"""Exercise the HTTP boundary without a listening socket, account or tunnel."""

from contextlib import redirect_stderr
from http.client import HTTPResponse
from io import BytesIO, StringIO
import json
from pathlib import Path
import runpy
import socket
from tempfile import TemporaryDirectory
from types import SimpleNamespace
import unittest
from unittest.mock import Mock, patch
from urllib.parse import urlencode

bridge = runpy.run_path(str(Path(__file__).resolve().parents[1] / 'scripts/dev/assistant_tunnel.py'))
CLIENT_ID = '12345678-1000-4000-abcd-000000000001'
CALLBACK = 'https://client.example/callback'
CLIENT = bridge['Client'](CLIENT_ID, CALLBACK)
LOCAL = 'http://127.0.0.1:18101'
ACCOUNT = 'https://sohub-account.forge.sowapps.com'
RESOURCE = 'https://sohub-mcp.forge.sowapps.com/mcp'
PRMD = '/.well-known/oauth-protected-resource/mcp'
ASMD = '/.well-known/oauth-authorization-server'
SECRET = 'X' * 43
AUTH = 'Authorization: Bearer ' + SECRET
CODE = dict(client_id=CLIENT_ID, grant_type='authorization_code', redirect_uri=CALLBACK,
            code_verifier='a' * 43, code=SECRET, scope='mcp', resource=RESOURCE)
REFRESH = dict(client_id=CLIENT_ID, grant_type='refresh_token', refresh_token=SECRET, resource=RESOURCE)
REVOKE = dict(client_id=CLIENT_ID, token=SECRET, token_type_hint='refresh_token')
TOKENS = dict(access_token=SECRET, refresh_token='Y' * 43, expires_in=300, token_type='Bearer', scope='mcp')


def upstream(status=200, body=b'{}', headers=()):
    lines = (f'HTTP/1.1 {status} Received', 'Content-Type: application/json',
             f'Content-Length: {len(body)}', *headers, '', '')
    raw = '\r\n'.join(lines).encode() + body
    response = HTTPResponse(SimpleNamespace(makefile=lambda _: BytesIO(raw)))
    response.begin()
    return response


class Boundary(unittest.TestCase):
    def setUp(self):
        # Replace the only outbound port, even when testing malformed inputs.
        self.factory = Mock()
        connection = patch.dict(bridge['forward'].__globals__, HTTPConnection=self.factory)
        connection.start()
        self.addCleanup(connection.stop)
        self.backend = self.factory.return_value
        self.backend.getresponse.return_value = upstream()

    def request(self, method, path, headers=(), data='', host='127.0.0.1:18101'):
        lines = (f'{method} {path} HTTP/1.1', f'Host: {host}', *headers,
                 f'Content-Length: {len(data)}', '', data)
        left, right = socket.socketpair()
        with left, right, redirect_stderr(StringIO()) as errors:
            left.settimeout(1)
            left.sendall('\r\n'.join(lines).encode())
            left.shutdown(socket.SHUT_WR)
            bridge['Bridge'](right, ('127.0.0.1', 1234), SimpleNamespace(client=CLIENT, observer=getattr(self,'observer',None)))
            right.close()
            with HTTPResponse(left) as result:
                result.begin()
                self.assertEqual(errors.getvalue(), '')
                self.assertEqual(result.getheader('Cache-Control'), 'no-store')
                self.assertNotIn('Set-Cookie', result.headers)
                self.assertNotIn('Access-Control-Allow-Origin', result.headers)
                return result.status, result.headers, result.read()

    def submit(self, path, form, *extra, suffix=''):
        headers = ('Content-Type: application/x-www-form-urlencoded', *extra)
        return self.request('POST', path, headers, urlencode(form) + suffix)

    def test_fixed_binding_and_configuration(self):
        with patch.object(bridge['ThreadingHTTPServer'], '__init__', return_value=None) as bind:
            bridge['Loopback'](CLIENT)
            bind.assert_called_once_with(('127.0.0.1', 18101), bridge['Bridge'])
        for client, uri in (('secret', CALLBACK), (CLIENT_ID, 'http://client.example/callback'),
                            (CLIENT_ID, CALLBACK + '#fragment'), (CLIENT_ID, 'https://a@b/c')):
            with self.assertRaises(ValueError):
                bridge['Client'](client, uri)

    def test_idle_connections_are_bounded(self):
        base = bridge['ThreadingHTTPServer']
        with patch.object(base, '__init__', return_value=None):
            server = bridge['Loopback'](CLIENT)
        with patch.object(base, 'process_request') as start, patch.object(base, 'shutdown_request') as drop:
            for connection in range(9):
                server.process_request(connection, None)
            self.assertEqual(start.call_count, 8)
            drop.assert_called_once_with(8)
            with patch.object(base, 'process_request_thread', side_effect=OSError):
                with self.assertRaises(OSError):
                    server.process_request_thread(0, None)
            server.process_request(9, None)
            start.assert_called_with(9, None)

    def test_discovery(self):
        status, headers, _ = self.request('GET', '/mcp')
        self.assertEqual(status, 401)
        self.assertEqual(headers['WWW-Authenticate'], f'Bearer resource_metadata="{LOCAL}{PRMD}"')
        resource = json.loads(self.request('GET', PRMD)[2])
        self.assertEqual(resource['resource'], RESOURCE)
        self.assertEqual(resource['authorization_servers'], [LOCAL])
        auth = json.loads(self.request('GET', ASMD)[2])
        self.assertEqual(auth['issuer'], ACCOUNT)
        self.assertEqual(auth['authorization_endpoint'], ACCOUNT + '/authorize')
        self.assertEqual(auth['token_endpoint'], LOCAL + '/token')
        self.assertEqual(auth['revocation_endpoint'], LOCAL + '/revoke')
        self.assertEqual(auth['token_endpoint_auth_methods_supported'], ['none'])
        self.assertEqual(auth['code_challenge_methods_supported'], ['S256'])
        self.assertEqual(auth['scopes_supported'], ['mcp'])
        self.assertNotIn('registration_endpoint', auth)
        probe = bridge['probe']
        def observe(host, path):
            code, headers, body = self.request('GET', path)
            return probe['Observation'](code, headers.get('WWW-Authenticate', ''), json.loads(body or b'{}'))
        self.assertTrue(all(ok for _, _, ok in probe['checks'](observe, LOCAL, LOCAL)))
        self.assertFalse(any(ok for _, _, ok in probe['checks'](observe)))
        self.factory.assert_not_called()

    def test_mcp(self):
        self.backend.getresponse.return_value = upstream(headers=(
            'Set-Cookie: x=1', 'Access-Control-Allow-Origin: *', 'Mcp-Session-Id: abc'))
        headers = (AUTH, 'Content-Type: application/json',
                   'Accept: application/json, text/event-stream', 'Mcp-Method: tools/list',
                   'MCP-Protocol-Version: 2026-07-28', 'X-Extra: discard')
        status, returned, body = self.request('POST', '/mcp', headers, '{}')
        self.assertEqual((status, returned['Mcp-Session-Id'], body), (200, 'abc', b'{}'))
        self.factory.assert_called_once_with('127.0.0.1', 8101, timeout=15)
        self.backend.request.assert_called_once_with('POST', '/mcp', b'{}', {
            'Content-Type': 'application/json', 'Authorization': 'Bearer ' + SECRET,
            'Host': 'sohub-mcp.forge.sowapps.com', 'X-Forwarded-Proto': 'https',
            'X-SoHub-Assistant-Client': CLIENT_ID,
            'Accept': 'application/json, text/event-stream', 'Mcp-Method': 'tools/list',
            'MCP-Protocol-Version': '2026-07-28'})
        for method, status in (('GET', 405), ('DELETE', 204)):
            self.backend.getresponse.return_value = upstream(status, b'')
            self.assertEqual(self.request(method, '/mcp', (AUTH, 'Mcp-Session-Id: abc'))[0], status)
            self.assertEqual(self.backend.request.call_args.args[0], method)
            self.assertEqual(self.backend.request.call_args.args[3]['Mcp-Session-Id'], 'abc')
            self.assertEqual(self.backend.request.call_args.args[3]['X-SoHub-Assistant-Client'], CLIENT_ID)

    def test_routing_and_header_refusals(self):
        for path in ('/register', '/authorize', '/account', '/token', '//mcp', '/mcp?x=' + SECRET,
                     'http://example.org/mcp', '/../mcp', '/%6dcp'):
            self.assertGreaterEqual(self.request('GET', path)[0], 400)
        for method in ('PUT', 'OPTIONS', 'HEAD', 'CONNECT'):
            self.assertGreaterEqual(self.request(method, '/mcp', (AUTH,))[0], 400)
        for bad in (AUTH, 'Host: localhost', 'Cookie: x=1', 'Origin: null', 'Content-Length: 0',
                    'x-sohub-assistant-client: ' + CLIENT_ID, 'X-Forwarded-Proto: http',
                    'X-HTTP-Method-Override: GET', 'Forwarded: host=example.org',
                    'Expect: 100-continue', 'Transfer-Encoding: chunked', 'Mcp-Name: a\r\n bad'):
            self.assertEqual(self.request('GET', '/mcp', (AUTH, bad))[0], 400)
        self.assertEqual(self.request('GET', '/mcp', (AUTH,), host='localhost:18101')[0], 400)
        for auth in ('Authorization: Basic abc', AUTH + 'y', AUTH[:-1], AUTH + '\tX'):
            self.assertGreaterEqual(self.request('GET', '/mcp', (auth,))[0], 400)
        self.assertEqual(self.request('POST', '/mcp', (AUTH,), '{}')[0], 415)
        self.factory.assert_not_called()

    def test_forwarding_metadata_does_not_control_mcp_routing(self):
        headers = (AUTH, 'Content-Type: application/json', 'X-Forwarded-Extra: discard',
                   'X-Forwarded-Host: example.invalid', 'X-Forwarded-Proto: http')
        self.assertEqual(self.request('POST', '/mcp', headers, '{}')[0], 200)
        actual = self.backend.request.call_args.args[3]
        self.assertEqual(actual['Host'], 'sohub-mcp.forge.sowapps.com')
        self.assertEqual({k:v for k,v in actual.items() if k.lower().startswith('x-forwarded-')},
                         {'X-Forwarded-Proto':'https'})
        for bad in ('x-forwarded-extra: duplicate', 'Cookie: x', 'Forwarded: host=invalid',
                    'X-SoHub-Assistant-Client: other', AUTH):
            self.assertEqual(self.request('POST','/mcp',headers+(bad,), '{}')[0],400)
        self.assertEqual(self.request('POST','/mcp',headers[1:], '{}')[0],401)
        self.assertEqual(self.submit('/token',CODE,'X-Forwarded-Extra: x')[0],400)
        self.factory.assert_called_once()

    def test_local_diagnosis_is_bounded_and_contains_no_payload(self):
        with TemporaryDirectory() as folder:
            path = Path(folder) / 'observations.json'
            self.observer = bridge['Observations'](path)
            self.backend.getresponse.return_value = upstream(body=b'{"result":{"tools":[]}}')
            self.request('POST','/mcp',(AUTH, 'Content-Type: application/json'), '{}')
            self.request('GET','/mcp')
            snapshot = json.loads(path.read_text())
            self.assertEqual(snapshot['tools/list']['tools'],0)
            self.assertEqual(snapshot['tools/list']['stage'],'upstream')
            self.assertEqual(snapshot['/mcp']['status'],401)
            self.backend.getresponse.return_value = upstream(body=json.dumps(TOKENS).encode())
            self.submit('/token', REFRESH)
            snapshot = json.loads(path.read_text())
            self.assertEqual(set(snapshot),{'refresh_token'})
            self.assertEqual(snapshot['refresh_token']['status'],200)
            self.backend.getresponse.return_value = upstream(body=b'{"result":{"tools":[{}]}}')
            headers = (AUTH, 'Content-Type: application/json', 'Mcp-Method: tools/list')
            self.request('POST','/mcp',headers, '{}')
            self.assertEqual(json.loads(path.read_text())['tools/list']['tools'],1)
            self.backend.getresponse.return_value = upstream(status=401, body=b'')
            self.request('POST','/mcp',headers, '{}')
            self.request('GET','/mcp',('Mcp-Method: tools/list',))
            denied = json.loads(path.read_text())['tools/list']
            self.assertEqual((denied['status'],denied['stage']),(401,'upstream'))
            self.assertNotIn('tools',denied)
            self.assertNotIn(SECRET,path.read_text())
            self.assertEqual(path.stat().st_mode & 0o777, 0o600)
            bridge['Observations'](path)
            self.assertEqual(json.loads(path.read_text()),{})
            self.observer = Mock(side_effect=OSError())
            self.assertEqual(self.request('GET','/mcp')[0],401)

    def test_catalogue_proof_belongs_to_one_grant(self):
        names = [dict(name=name) for name in bridge['PERSONAL']]
        def proof(tools):
            body = json.dumps(dict(result=dict(tools=tools))).encode()
            return bridge['outcome']('/mcp',200,'upstream',body)
        with TemporaryDirectory() as folder:
            ledger = bridge['Observations'](Path(folder)/'observations.json')
            self.assertTrue(proof(names)['personal'])
            self.assertTrue(proof([dict(name=name) for name in bridge['WITH_PEERS']])['with_peers'])
            stable = [dict(name=name) for name in bridge['STABLE']]
            for missing in stable:
                self.assertFalse(proof([tool for tool in stable if tool != missing])['stable'])
            self.assertTrue(proof(stable + [dict(name='extra')])['stable'])
            self.assertFalse(proof(stable + stable)['stable'])
            self.assertFalse(proof(names)['with_peers'])
            self.assertFalse(proof(names[:-1]+[names[0]])['personal'])
            ledger(proof(names))
            ledger(dict(path='/token',grant='authorization_code',stage='upstream',status=200),bearer=b'new')
            self.assertNotIn('tools/list',ledger.results)
            ledger(proof(names), bearer=b'old')
            self.assertNotIn('personal',ledger.results['tools/list'])
            ledger(proof(names), bearer=b'new')
            self.assertTrue(ledger.results['tools/list']['personal'])
            self.assertNotIn('new',ledger.path.read_text())

    def test_exchange_refresh_revoke(self):
        for path, form in (('/token', CODE), ('/token', REFRESH), ('/revoke', REVOKE)):
            body = json.dumps(TOKENS).encode() if path == '/token' else b''
            self.backend.getresponse.return_value = upstream(body=body)
            status, _, reply = self.submit(path, form)
            self.assertEqual((status, reply), (200, body))
            self.backend.request.assert_called_with('POST', path, urlencode(form).encode(), {
                'Host': 'sohub-account.forge.sowapps.com', 'X-Forwarded-Proto': 'https',
                'Content-Type': 'application/x-www-form-urlencoded'})

    def test_dedicated_grant_only(self):
        for changes in (dict(client_id=CLIENT_ID[:-1] + '2'), dict(client_secret='a'), dict(scope='openid'),
                        dict(code_verifier='a'), dict(code='a'), dict(redirect_uri=CALLBACK + '/other'),
                        dict(resource=LOCAL), dict(grant_type='client_credentials')):
            self.assertEqual(self.submit('/token', CODE | changes)[0], 400)
        self.assertEqual(self.submit('/token', REFRESH | dict(code='x'))[0], 400)
        self.assertEqual(self.submit('/token', REFRESH, AUTH)[0], 400)
        for suffix in ('&client_id=' + CLIENT_ID, '&token[]=x', '&foo', '&%74oken=x'):
            self.assertEqual(self.submit('/revoke', REVOKE, suffix=suffix)[0], 400)
        self.assertEqual(self.submit('/revoke', REVOKE | dict(client_id='other'))[0], 400)
        self.assertEqual(self.submit('/token', REFRESH, suffix='&x=' + 'a' * 8192)[0], 413)
        self.factory.assert_not_called()

    def test_failures_do_not_replay_or_disclose(self):
        for response in (upstream(302, headers=('Location: https://example.org',)),
                         upstream(500, SECRET.encode()), upstream(body=b'<html>'),
                         upstream(body=json.dumps(TOKENS | dict(id_token=SECRET)).encode()),
                         upstream(body=b'x' * 8193), TimeoutError(SECRET)):
            self.backend.reset_mock()
            self.backend.getresponse.side_effect = [response]
            status, headers, body = self.submit('/token', CODE)
            self.assertEqual((status, body), (502, b''))
            self.assertNotIn('Location', headers)
            self.backend.request.assert_called_once()
            self.backend.close.assert_called_once()


if __name__ == '__main__':
    unittest.main()
