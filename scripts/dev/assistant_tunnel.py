#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Private FORGE bridge for a dedicated public OAuth client. See docs/assistant-tunnel.md."""

import argparse
from dataclasses import dataclass
from hashlib import sha256
from http.client import HTTPConnection, HTTPException
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
import json
from pathlib import Path
import re
import runpy
from tempfile import NamedTemporaryFile
from threading import BoundedSemaphore, Lock
from time import time
from urllib.parse import parse_qsl, urlencode, urlsplit
from uuid import UUID

probe = runpy.run_path(str(Path(__file__).with_name('assistant.py')))
LISTEN = probe['LISTEN']
HOST = f'{LISTEN[0]}:{LISTEN[1]}'
LOCAL = probe['LOCAL']
RESOURCE = probe['RESOURCE']
ISSUER = probe['ISSUER']
MCP = urlsplit(RESOURCE).path
METADATA = probe['METADATA']
DISCOVERY = probe['DISCOVERY']
TOKEN = r'[A-Za-z0-9_-]{43}'
FORM = 'application/x-www-form-urlencoded'
JSON = 'application/json'
MAX_MCP = 1024 * 1024
MAX_OAUTH = 8192
PERSONAL = frozenset(f'sohub_1_messages_{operation}_v1'
                     for operation in ('send', 'list', 'get', 'inbox', 'receive'))
WITH_PEERS = PERSONAL | {'sohub_1_agents_list_v1','sohub_1_agents_send_v1'}
STABLE = WITH_PEERS | {'sohub_1_features_list_v1', 'sohub_1_projects_list_v1', 'sohub_1_projects_trial_v1',
                       'sohub_1_documents_get_v1', 'sohub_1_agents_resolve_v1'}

# Harpoon discovers the local machine routes through the first authorization
# server. Browser authorization and the returned "iss" remain on the account.
DOCUMENTS = {
    METADATA: {
        'resource': RESOURCE,
        'authorization_servers': [LOCAL],
        'scopes_supported': ['mcp'],
        'bearer_methods_supported': ['header'],
    },
    DISCOVERY: {
        'issuer': ISSUER,
        'authorization_endpoint': ISSUER + '/authorize',
        'token_endpoint': LOCAL + '/token',
        'revocation_endpoint': LOCAL + '/revoke',
        'authorization_response_iss_parameter_supported': True,
        'response_types_supported': ['code'],
        'grant_types_supported': ['authorization_code', 'refresh_token'],
        'code_challenge_methods_supported': ['S256'],
        'token_endpoint_auth_methods_supported': ['none'],
        'revocation_endpoint_auth_methods_supported': ['none'],
        'scopes_supported': ['mcp'],
    },
}


class Refused(Exception):
    def __init__(self, status=400):
        self.status = status


@dataclass(frozen=True)
class Client:
    client_id: str
    redirect_uri: str

    def __post_init__(self):
        uri = urlsplit(self.redirect_uri)
        if (str(UUID(self.client_id)) != self.client_id
                or not re.fullmatch(r'https://[A-Za-z0-9.-]+/[!-~]*', self.redirect_uri)
                or not uri.hostname or any(c in self.redirect_uri for c in '?#\\')):
            raise ValueError()

    def form(self, path, body):
        try:
            pairs = parse_qsl(body.decode('ascii'), strict_parsing=True, errors='strict',
                              keep_blank_values=True, max_num_fields=7)
        except ValueError:
            raise Refused() from None
        fields = dict(pairs)
        if len(fields) != len(pairs) or fields.get('client_id') != self.client_id:
            raise Refused()
        required = {'client_id'}
        if path == '/revoke':
            required.add('token')
            if 'token_type_hint' in fields:
                required.add('token_type_hint')
                if fields['token_type_hint'] not in ('access_token', 'refresh_token'):
                    raise Refused()
            credential = 'token'
        else:
            required.update(('grant_type', 'resource'))
            if fields.get('resource') != RESOURCE:
                raise Refused()
            if fields.get('scope') == 'mcp':
                required.add('scope')
            if fields.get('grant_type') == 'authorization_code':
                required.update(('code', 'code_verifier', 'redirect_uri'))
                if (fields.get('redirect_uri') != self.redirect_uri
                        or not re.fullmatch(r'[A-Za-z0-9._~-]{43,128}', fields.get('code_verifier', ''))):
                    raise Refused()
                credential = 'code'
            elif fields.get('grant_type') == 'refresh_token':
                required.add('refresh_token')
                credential = 'refresh_token'
            else:
                raise Refused()
        if fields.keys() != required or not re.fullmatch(TOKEN, fields[credential]):
            raise Refused()
        # Re-encode validated fields. Never forward raw PHP parameter syntax.
        return urlencode(fields).encode('ascii')


def header(headers, name, default=None):
    values = headers.get_all(name, [])
    if not values:
        return default
    if len(values) != 1 or not re.fullmatch(r'[ -~]{1,1024}', values[0]):
        raise Refused()
    return values[0]


def mcp_headers(headers):
    forwarded = {}
    for key in ('Accept', 'Mcp-Method', 'Mcp-Name', 'Mcp-Session-Id', 'MCP-Protocol-Version'):
        value = header(headers, key)
        if value is not None:
            forwarded[key] = value
    auth = header(headers, 'Authorization')
    if auth is None or not re.fullmatch('Bearer ' + TOKEN, auth):
        raise Refused(401)
    forwarded['Authorization'] = auth
    return forwarded


def upstream_response(response, path):
    status = response.status
    if not (200 <= status < 300 or 400 <= status < 500):
        raise Refused(502)
    limit = MAX_MCP if path == MCP else MAX_OAUTH
    body = response.read(limit + 1)
    if len(body) > limit or response.length:
        raise Refused(502)
    headers = {}
    if body:
        if response.headers.get_content_type() != JSON or 'Content-Encoding' in response.headers:
            raise Refused(502)
        document = json.loads(body)
        if not isinstance(document, dict):
            raise Refused(502)
        if path == '/token' and status == 200:
            if (document.keys() != {'access_token', 'refresh_token', 'expires_in', 'scope', 'token_type'}
                    or document['scope'] != 'mcp' or document['token_type'] != 'Bearer'
                    or type(document['expires_in']) is not int or document['expires_in'] <= 0
                    or any(not isinstance(document[key], str) or not re.fullmatch(TOKEN, document[key])
                           for key in ('access_token', 'refresh_token'))):
                raise Refused(502)
        elif path != MCP and (status != 400 or document != {'error': 'invalid_grant'}):
            raise Refused(502)
        headers['Content-Type'] = JSON
    elif path == '/token' and status == 200:
        raise Refused(502)
    if path == MCP:
        for key, pattern in (('Mcp-Session-Id', r'[!-~]{1,256}'), ('Retry-After', r'[0-9]{1,6}')):
            values = response.headers.get_all(key, [])
            if values:
                if len(values) != 1 or not re.fullmatch(pattern, values[0]):
                    raise Refused(502)
                headers[key] = values[0]
    return status, headers, body


def forward(method, path, headers, body):
    headers['Host'] = probe['MCP'] if path == MCP else probe['ACCOUNT']
    headers['X-Forwarded-Proto'] = 'https'
    connection = HTTPConnection('127.0.0.1', 8101, timeout=15)
    try:
        connection.request(method, path, body, headers)
        with connection.getresponse() as response:
            return upstream_response(response, path)
    except (HTTPException, OSError, ValueError, RecursionError):
        # The request may already have taken effect. Never retry.
        raise Refused(502) from None
    finally:
        connection.close()


class Observations:
    """Keep only the latest result per fixed stage in the private runtime directory."""

    def __init__(self, path):
        self.path = path
        self.lock = Lock()
        self.results = {}
        self.active_bearer = None
        self.save()

    def save(self):
        with NamedTemporaryFile('w', dir=self.path.parent, delete=False) as out:
            try:
                json.dump(self.results, out)
                out.close()
                Path(out.name).replace(self.path)
            finally:
                Path(out.name).unlink(missing_ok=True)

    def __call__(self, event, *, bearer=None):
        key = event.get('method') or event.get('grant') or event['path']
        with self.lock:
            if event['path'] == '/token' and event['status'] == 200:
                self.active_bearer = bearer
                # Discovery and failures on the old access token are stale after rotation.
                self.results.clear()
            if key == 'tools/list' and self.active_bearer and self.active_bearer != bearer:
                # Another token's response can finish after the new code exchange.
                # Never turn an ambiguous success into a prompt to send a message.
                event = dict(path=MCP, stage='uncertain', status=event['status'], method=key)
            self.results[key] = dict(event, at=int(time()))
            self.save()


def outcome(path, status, stage, body, method=None, grant=None):
    # Never retain arbitrary paths, HTTP fields, names, credentials or message contents.
    event = dict(path=path, status=status, stage=stage)
    if path == '/token' and grant in ('authorization_code', 'refresh_token'):
        event['grant'] = grant
    if path == MCP and method in ('initialize', 'tools/list', 'tools/call'):
        event['method'] = method
    if path == MCP and body:
        rpc = json.loads(body)
        result = rpc.get('result')
        error = rpc.get('error')
        if isinstance(result, dict) and isinstance(result.get('tools'), list):
            tools = result['tools']
            names = {tool['name'] for tool in tools if isinstance(tool, dict)
                     and isinstance(tool.get('name'), str)}
            complete = len(tools)==len(names) and 'nextCursor' not in result
            event.update(method='tools/list', tools=len(tools), personal=complete and names==PERSONAL,
                         with_peers=complete and names==WITH_PEERS,
                         stable=complete and STABLE <= names)
        if isinstance(error, dict) and type(error.get('code')) is int:
            event['error'] = error['code']
    return event


class Bridge(BaseHTTPRequestHandler):
    timeout = 10

    def log_message(self, *args):
        pass  # Even a malformed request line can contain credentials.

    def send_error(self, code, *args):
        self.reply(code, {}, b'')

    def reply(self, status, headers, body):
        self.close_connection = True
        self.send_response_only(status)
        self.send_header('Cache-Control', 'no-store')
        self.send_header('X-Content-Type-Options', 'nosniff')
        self.send_header('Connection', 'close')
        if status != 204:
            self.send_header('Content-Length', str(len(body)))
        if status == 401 and self.path == MCP:
            self.send_header('WWW-Authenticate', f'Bearer resource_metadata="{LOCAL}{METADATA}"')
        for key, value in headers.items():
            self.send_header(key, value)
        self.end_headers()
        self.wfile.write(body)

    def request_body(self, media_type, limit):
        raw = header(self.headers, 'Content-Length', '0')
        if not re.fullmatch(r'[0-9]{1,9}', raw):
            raise Refused()
        length = int(raw)
        if self.command != 'POST':
            if length:
                raise Refused()
            return None
        if not 0 < length <= limit:
            raise Refused(413 if length else 400)
        content = header(self.headers, 'Content-Type', '').lower()
        if content.split(';', 1)[0].strip() != media_type:
            raise Refused(415)
        body = self.rfile.read(length)
        if len(body) != length:
            raise Refused()
        return body

    def validate_proxy_headers(self):
        # Tunnel clients attach routing hints to tool requests. They are never
        # copied by mcp_headers. Reject ambiguous fields before authentication.
        for name in self.headers:
            if name.lower().startswith('x-forwarded-'):
                if self.path != MCP or self.command != 'POST':
                    raise Refused()
                header(self.headers, name)

    def dispatch(self):
        self.validate_proxy_headers()
        if (self.request_version not in ('HTTP/1.0', 'HTTP/1.1')
                or self.requestline != f'{self.command} {self.path} {self.request_version}'
                or self.headers.defects or header(self.headers, 'Host') != HOST
                or any(name.lower().startswith('x-sohub-') for name in self.headers)
                or any(name in self.headers for name in (
                    'Forwarded', 'X-Original-URL', 'X-Rewrite-URL', 'X-HTTP-Method-Override',
                    'Origin', 'Referer', 'Cookie', 'Transfer-Encoding', 'Content-Encoding', 'Expect'))):
            raise Refused()
        if self.path == MCP:
            headers = mcp_headers(self.headers)
            headers['X-SoHub-Assistant-Client'] = self.server.client.client_id
            body = self.request_body(JSON, MAX_MCP)
            if body is not None:
                headers['Content-Type'] = JSON
            self.stage = 'upstream'
            return forward(self.command, MCP, headers, body)
        if 'Authorization' in self.headers:
            raise Refused()
        if self.path in DOCUMENTS and self.command == 'GET':
            self.request_body(None, 0)
            return 200, {'Content-Type': JSON}, json.dumps(DOCUMENTS[self.path]).encode()
        if self.path in ('/token', '/revoke') and self.command == 'POST':
            body = self.server.client.form(self.path, self.request_body(FORM, MAX_OAUTH))
            self.grant = dict(parse_qsl(body.decode('ascii'))).get('grant_type')
            self.stage = 'upstream'
            return forward('POST', self.path, {'Content-Type': FORM}, body)
        raise Refused(404)

    def handle_route(self):
        self.stage = 'bridge'
        self.grant = None
        try:
            response = self.dispatch()
        except Refused as refused:
            response = refused.status, {}, b''
        observer = getattr(self.server, 'observer', None)
        if observer and self.path in (MCP, '/token', '/revoke'):
            try:
                method = self.headers.get('Mcp-Method') if self.command == 'POST' else None
                event = outcome(self.path, response[0], self.stage, response[2], method, self.grant)
                if self.path == MCP and self.command == 'POST':
                    event.setdefault('method', 'tool-post')
                bearer = None
                if self.path == '/token' and response[0] == 200:
                    bearer = 'Bearer ' + json.loads(response[2])['access_token']
                elif self.path == MCP:
                    bearer = self.headers.get('Authorization')
                # Only a transient fingerprint reaches the observer lock, never the snapshot.
                observer(event, bearer=sha256(bearer.encode()).digest() if bearer else None)
            except OSError:
                # Losing diagnostics must never trigger replay of a committed effect.
                pass
        self.reply(*response)

    do_GET = do_POST = do_DELETE = handle_route


class Loopback(ThreadingHTTPServer):
    def __init__(self, client, observer=None):
        self.observer = observer
        self.client = client
        self.slots = BoundedSemaphore(8)
        super().__init__(LISTEN, Bridge)

    def process_request(self, request, client_address):
        # A speculative idle TCP connection must not block other requests.
        if not self.slots.acquire(blocking=False):
            self.shutdown_request(request)
            return
        try:
            super().process_request(request, client_address)
        except Exception:
            self.slots.release()
            raise

    def process_request_thread(self, request, client_address):
        try:
            super().process_request_thread(request, client_address)
        finally:
            self.slots.release()

    def handle_error(self, request, client_address):
        pass  # Suppress socketserver tracebacks with request data.


def main():
    parser = argparse.ArgumentParser(allow_abbrev=False)
    parser.add_argument('--client-id', required=True)
    parser.add_argument('--redirect-uri', required=True)
    args = parser.parse_args()
    try:
        client = Client(args.client_id, args.redirect_uri)
    except ValueError:
        parser.error('Expected a canonical UUID and the registered HTTPS callback.')
    with Loopback(client) as server:
        server.serve_forever()


if __name__ == '__main__':
    main()
