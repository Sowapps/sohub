# @author Florent HAZARD <f.hazard@sowapps.com>
"""Outbound workstation adapter. The MCP client owns the only process."""
import base64
import fcntl
import hashlib
import http.client
import json
import os
from pathlib import Path
import re
import secrets
import stat
import sys
import tempfile
import threading
import time
import uuid
from urllib.parse import quote, unquote, urlencode

from exchange import Exchange, ReadPermissions, REACTION_ROUTES, TASK_ROUTES, attachment_name, check, identifier, seconds, stamp, write
from reception import classify, explain, policy, Transfer

HUB = 'sohub.forge.sowapps.com'
MCP = 'sohub-mcp.forge.sowapps.com'
INTAKE = '/api/v1/workstation/request'
VERSION = '2026-07-28'
ROOT = Path.home() / '.local/state/sohub/claude'
READS = ('deliveries.poll.v1', 'deliveries.original.v1')
API = READS + ('deliveries.dispatch.v1', 'deliveries.ack.v1', 'sessions.activity.v1')
CHANNEL = ['paired-author', 'images']


def public_read(value):
    """Local administrator opt-in for one reviewed public document. Never open its contents."""
    if not value or len(value) > 512 or not re.fullmatch(
            r'(?:/[A-Za-z0-9_-][A-Za-z0-9._-]*)+/(?:README\.md|LICENSE|CHANGELOG\.md)', value):
        return None
    path = Path(value)

    def fingerprint():
        try:
            details = path.lstat()
            if (path.resolve(strict=True) == path and stat.S_ISREG(details.st_mode)
                    and details.st_nlink == 1 and not (details.st_mode & 0o022)
                    and details.st_uid in (0, os.geteuid())):
                return details.st_dev, details.st_ino, details.st_ctime_ns, details.st_size
        except (OSError, RuntimeError):
            pass
        return None

    original = fingerprint()
    return ReadPermissions(value, lambda: fingerprint() == original) if original else None


def private(root):
    check(root.is_absolute() and root.resolve() == root)
    info = root.lstat()
    check(info.st_uid == os.geteuid() and stat.S_ISDIR(info.st_mode) and stat.S_IMODE(info.st_mode) == 0o700)


def read(path):
    fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    with os.fdopen(fd, 'rb') as stream:
        info = os.fstat(fd)
        check(info.st_uid == os.geteuid() and stat.S_ISREG(info.st_mode) and info.st_nlink == 1
              and stat.S_IMODE(info.st_mode) == 0o600 and 0 < info.st_size <= 131072)
        return stream.read(131073)


def keys(root):
    data = json.loads(read(root/'keys.json'))
    check(set(data) == {'lease', 'host', 'session'} and len(set(data.values())) == 3)
    for value in data.values():
        check(re.fullmatch(r'sh_[0-9a-f]{64}', value))
    return data


def prepare(root=ROOT):
    root.mkdir(mode=0o700, parents=True, exist_ok=True)
    private(root)
    path = root/'keys.json'
    if not path.exists():
        with os.fdopen(os.open(path, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600), 'w') as stream:
            json.dump({k: 'sh_'+secrets.token_hex(32) for k in ('host', 'session', 'lease')}, stream)
            stream.flush()
            os.fsync(stream.fileno())
    # Approved installation channel only. This document contains no bearer or account name.
    return {k: hashlib.sha256(v.encode()).hexdigest() for k, v in keys(root).items()}


def attachment(reply, headers):
    """Validate metadata independently of the untrusted upload name. Never use it as a path."""
    check(reply.status == 200 and reply.getheader('Content-Type', '').lower() == 'application/octet-stream')
    media = reply.getheader('X-SoHub-Media')
    opaque = media == 'application/octet-stream'
    check(('X-SoHub-Answer' in headers) if opaque else
          media in ('image/jpeg', 'image/png', 'image/webp', 'application/pdf', 'text/plain'))
    encoded = reply.getheader('X-SoHub-Name', '')
    name = unquote(encoded, errors='strict')
    attachment_name(name, 200 if opaque else 1024)
    check(quote(name, safe='') == encoded)
    digest = reply.getheader('X-SoHub-Digest')
    check(isinstance(digest, str) and re.fullmatch('[a-f0-9]{64}', digest))
    if 'X-SoHub-Answer' in headers:
        check(reply.getheader('X-SoHub-Answer') == headers['X-SoHub-Answer'])
    offset = int(headers.get('X-SoHub-Offset', '0'))
    total = reply.getheader('X-SoHub-Size')
    if offset or total is not None or reply.getheader('X-SoHub-Offset') is not None:
        check(isinstance(total, str) and re.fullmatch('[1-9][0-9]{0,6}', total)
              and reply.getheader('X-SoHub-Offset') == str(offset))
    try:
        body = reply.read(8388609)
    except http.client.IncompleteRead as short:
        body = short.partial
    size = int(total) if total is not None else len(body)
    check(0 < len(body) <= size-offset and size <= 8388608
          and reply.getheader('Content-Length') in (None, str(size-offset)))
    return dict(name=name, media=media, digest=digest, size=size), body


class Unauthenticated(PermissionError):
    """HTTP 401 rejects the request before MCP executes a tool."""


class Gateway:
    def __init__(self, root, factory=http.client.HTTPSConnection):
        self.root, self.factory = root, factory
        self.credentials = keys(root)
        self.idle = 2

    def request_enrollment(self):
        prints = {k: hashlib.sha256(v.encode()).hexdigest() for k, v in self.credentials.items()}
        body = json.dumps(prints, sort_keys=True, separators=(',', ':')).encode('ascii')
        result = self.request('intake', INTAKE, body)
        check(set(result) == {'receipt'} and re.fullmatch('[0-9a-f]{32}', result['receipt']))
        return dict(receipt=result['receipt'], sha256=hashlib.sha256(body).hexdigest())

    def request(self, name, path, body, headers=None):
        host = MCP if name == 'session' else HUB
        picture = name == 'host' and path.startswith('/api/v1/images/') and '?ticket=' in path
        outer = read(self.root/'forge').decode('ascii').removesuffix('\n').removesuffix('\r')
        check(re.fullmatch(r'Basic [a-zA-Z0-9+/]+=*', outer) and b':' in base64.b64decode(outer[6:], validate=True))
        fields = {'Accept': 'application/json', 'Content-Type': 'application/json', 'Authorization': outer}
        if name == 'attachment':
            check(body is None and path.startswith('/api/v1/form-files/'))
            identifier(path.removeprefix('/api/v1/form-files/'))
            headers = headers or {}
            check(set(headers)-{'X-SoHub-Answer'} in (set(), {'X-SoHub-Offset','X-SoHub-Digest'}))
            if 'X-SoHub-Answer' in headers:
                identifier(headers['X-SoHub-Answer'])
            if 'X-SoHub-Offset' in headers:
                check(re.fullmatch('[1-9][0-9]{0,6}', headers['X-SoHub-Offset'])
                      and re.fullmatch('[a-f0-9]{64}', headers['X-SoHub-Digest']))
            fields.update(headers)
            fields['Accept'] = 'application/octet-stream'
            fields['X-SoHub-Authorization'] = 'Bearer '+self.credentials['session']
        elif name == 'intake':
            check(path == INTAKE and body is not None and headers is None)
        else:
            check(path != INTAKE)
            fields['X-SoHub-Authorization'] = 'Bearer '+self.credentials[name]
            fields.update(headers or {})
            if picture:
                fields['Accept'] = 'application/octet-stream'
        connection = self.factory(host, timeout=8)
        try:
            connection.request('GET' if body is None else 'POST', path, body=body, headers=fields)
            reply = connection.getresponse()
            if reply.status == 401:
                raise Unauthenticated()
            if reply.status == 403:
                raise PermissionError()
            if reply.status == 429:
                raise BlockingIOError()
            if reply.status >= 500:
                raise OSError()
            if name == 'attachment':
                return attachment(reply, headers)
            if picture:
                check(reply.status == 200 and reply.getheader('Content-Type', '').lower() == 'application/octet-stream')
                data = reply.read(8388609)
                check(0 < len(data) <= 8388608 and reply.getheader('Content-Length') in (None, str(len(data))))
                return data
            check(reply.status in ((202,) if name == 'intake' else (200, 202))
                  and reply.getheader('Content-Type','').split(';')[0] == 'application/json')
            raw = reply.read(262145)
            check(len(raw) <= 262144)
            # A bounded HTTPResponse.read can silently return a short body on disconnect.
            length = reply.getheader('Content-Length')
            if length and length.isdigit() and len(raw) < int(length):
                raise http.client.IncompleteRead(raw)
            wait = reply.getheader('SoHub-Idle-Seconds')
            if wait and wait.isdigit():
                self.idle = min(12, max(1, int(wait)))
            result = json.loads(raw)
            check(isinstance(result, dict))
            return result
        finally:
            connection.close()

    def refresh(self):
        return self.request('lease', '/api/v1/workstation/lease', b'', {'X-SoHub-Channel': ', '.join(CHANNEL)})

    def photo(self, image, attempt, original=None):
        path = '/api/v1/images/' + identifier(image)
        headers = {'X-SoHub-Attempt': identifier(attempt)}
        if original is not None:
            headers['X-SoHub-Original'] = identifier(original)
        metadata = self.request('host', path, None, headers)
        ticket = metadata['ticket']
        check(re.fullmatch(r'[0-9]{10}\.[a-f0-9]{64}', ticket) and int(ticket[:10]) > time.time())
        body = self.request('host', path+'?ticket='+ticket, None, headers)
        media = metadata['type']
        check(hashlib.sha256(body).hexdigest() == metadata['digest'] and (
            (media == 'image/png' and body.startswith(b'\x89PNG\r\n\x1a\n')) or
            (media == 'image/jpeg' and body.startswith(b'\xff\xd8\xff')) or
            (media == 'image/webp' and body.startswith(b'RIFF') and body[8:12] == b'WEBP')))
        return media, body

    def call(self, operation, params):
        if operation in API:
            path = '/api/v1/'+operation
            if operation in READS:
                return self.request('host', path+('?' + urlencode(params) if params else ''), None)
            return self.request('host', path, json.dumps(params).encode())
        check(operation in ('agents.list.v1', 'agents.send.v1', 'agents.resolve.v1', 'messages.send.v1')
              or operation in TASK_ROUTES.values() or operation in REACTION_ROUTES.values())
        tool = 'sohub_1_'+operation.replace('.', '_')
        method = 'tools/call'
        rpc = params.get('request_id', 'list')
        meta = {'io.modelcontextprotocol/protocolVersion': VERSION, 'io.modelcontextprotocol/clientCapabilities': {}}
        body = dict(jsonrpc='2.0', id=rpc, method=method, params=dict(_meta=meta, name=tool, arguments=params))
        result = self.request('session', '/mcp', json.dumps(body).encode(), {
            'Accept': 'application/json, text/event-stream', 'Mcp-Protocol-Version': VERSION,
            'Mcp-Method': method, 'Mcp-Name': tool})
        check(result.get('jsonrpc') == '2.0' and result.get('id') == rpc and 'error' not in result
              and not result['result'].get('isError'))
        return result['result']['structuredContent']


class Workstation:
    require_confirmation = True

    def __init__(self, root, gateway, introduction=None, permissions=None):
        private(root)
        self.downloads = []
        self.settings = None
        self.pictures = {}
        self.permissions = permissions
        self.owner = os.open(root, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
        try:
            fcntl.flock(self.owner, fcntl.LOCK_EX | fcntl.LOCK_NB)
            self.root, self.gateway = root, gateway
            self.introduction = introduction or 'Bonjour, la connexion avec Claude est établie.'
            self.path = root/'receipts.json'
            self.state = json.loads(read(self.path)) if self.path.exists() else {}
            self.exchange = None
            self.lock = threading.Lock()
            self.refresh_at = self.report_at = 0
        except BaseException:
            self.close()
            raise

    def save(self):
        fd, tmp = tempfile.mkstemp(dir=self.root)
        with os.fdopen(fd, 'w') as out:
            json.dump(self.state, out)
            out.flush()
            os.fsync(out.fileno())
        os.replace(tmp, self.path)
        os.fsync(self.owner)

    def refresh(self):
        self.exchange = None
        lease = dict(self.gateway.refresh())
        features = lease.pop('features', [])
        check(features in ([], CHANNEL[:1], CHANNEL))
        check(set(lease) == {'contact', 'instance', 'recipient', 'until'} and type(lease['until']) is int
              and time.time() + 60 < lease['until'] <= time.time()+86500)
        self.contact, self.instance, recipient = (identifier(lease[k]) for k in ('contact','instance','recipient'))
        self.exchange = Exchange(self.call, self.contact, self.instance, recipient,
                                 state=self.state.setdefault('exchange', {}), save=self.save,
                                 paired_author='paired-author' in features,
                                 photos=self.collect if 'images' in features else None,
                                 permissions=self.permissions, prepare_message=self._represent)
        if 'notices' in self.state:
            self.exchange.state['notices'] = self.state.pop('notices')
        self.save()
        self.refresh_at = min(time.time()+3600, lease['until']-60)
        self.report_at = 0

    def call(self, operation, params):
        for attempt in range(2):
            try:
                if operation == 'deliveries.poll.v1':
                    self.settings = None
                    reply = self.gateway.call(operation, dict(params, reception=self.contact))
                    self.settings = policy(reply['result'], self.contact, self.instance)
                    return reply
                return self.gateway.call(operation, params)
            except PermissionError:
                # The next operation must verify the original binding again, even before the hourly check.
                self.refresh_at = 0
                raise
            except BlockingIOError:
                raise
            except (OSError, http.client.HTTPException):
                # Recover a lost publication receipt once using the same immutable intent.
                # The poller handles delivery proofs. A dispatch never gets an automatic replay.
                if attempt or operation not in ('messages.send.v1', 'agents.send.v1') or time.time() >= min(
                        self.refresh_at, seconds(params['expires_at'])):
                    raise

    def introduce(self):
        # A first contact has no mobile parent. The endpoint is pinned by
        # refresh(), never taken from an event, argument or agent text.
        if self.state.get('introduced'):
            return
        pending = self.state.get('opening')
        if not pending:
            pending = write(time.time()+3600, dict(
                target=dict(kind='contact_point', id=self.exchange.recipient),
                content=dict(type='text', version=1, text=self.introduction)))
            pending['request_id'] = str(uuid.uuid5(uuid.UUID(self.instance), 'sohub.workstation.opening'))
            self.state['opening'] = pending
            self.save()
        check(pending['input']['target'] == dict(kind='contact_point', id=self.exchange.recipient))
        if seconds(pending['expires_at']) <= time.time():
            # An ambiguous outcome never justifies a second greeting.
            self.state['introduced'] = 'unconfirmed'
        else:
            result = self.call('messages.send.v1', pending)
            check(result.get('request_id') == pending['request_id'] and result['result']['state'] == 'recorded')
            self.state['introduced'] = identifier(result['result']['id'])
        self.state.pop('opening')
        self.save()

    def expire(self, close=False):
        self.pictures = {key: value for key, value in self.pictures.items() if not close and value[2] > time.time()}
        kept = []
        for handle, size, until in self.downloads:
            if close or time.time() >= until:
                handle.close()
            else:
                kept.append((handle, size, until))
        self.downloads = kept

    def collect(self, message, attempt, images, deadline):
        """Bounded, process-local pictures. Publish a complete set or none of it."""
        self.expire()
        check(len(self.pictures) + len(images) <= 32)
        size = sum(len(body) for _, body, _ in self.pictures.values())
        pictures = {}
        for image in images:
            check(time.time() < min(deadline, self.refresh_at))
            try:
                media, body = self.gateway.photo(image, attempt)
            except PermissionError:
                self.refresh_at = 0
                raise
            size += len(body)
            check(0 < len(body) <= 8388608 and size <= 67108864 and time.time() < min(deadline, self.refresh_at))
            self._mode('image', len(body), False)
            pictures[message, image] = (media, body, time.time()+600)
        self.pictures.update(pictures)

    def reception(self, kind, size):
        with self.lock:
            check(self.exchange and time.time() < self.refresh_at and self.settings is not None)
            return explain(self.settings, kind, size, images=self.exchange.photos is not None)

    def _mode(self, kind, size, opening=True):
        if opening:
            # A recovery tool can run before the first normal poll after restart.
            # Recheck overrides without touching dispatch, cursor or delivery evidence.
            self.call('deliveries.poll.v1', {})
        check(self.settings is not None)
        mode = explain(self.settings, kind, size, opening)['mode']
        check(mode != 'refuse')
        return mode

    def _store(self, body, extension):
        self.expire()
        check(len(self.downloads) < 32 and sum(size for _, size, _ in self.downloads)+len(body) <= 67108864)
        setting = self.root / (identifier(self.contact)+'.transfer')
        path = None
        if os.path.lexists(setting):
            name = read(setting).decode('utf-8').removesuffix('\n')
            check(name and not any(ord(c)<32 or ord(c)==127 for c in name))
            path = self.root / name
        handle = Transfer(path, body, extension)
        until = int(time.time()) + 600
        self.downloads.append((handle, len(body), until))
        return dict(path=handle.name, until=until)

    def _represent(self, event, opening=False):
        if event.get('kind') == 'peer':
            return event
        text = event['text']
        data = text.encode('utf-8')
        mode = self._mode(classify(text), len(data), opening)
        if mode == 'inline':
            return event
        if mode == 'reference':
            return dict(event, text='Read the full text through sohub_message with message_id='+event['id']+'.')
        saved = self._store(data, 'txt')
        if opening:
            return dict(event, text_file=saved, text=None)
        return dict(event, text='Read the complete UTF-8 message in the temporary file '+
                    json.dumps(saved['path'], ensure_ascii=False)+'.')

    def original(self, message):
        with self.lock:
            self.refresh()
            record, _, candidates = self.exchange.original(message)
            return self._represent(record, True), candidates

    def photo(self, message, image, historical=False):
        with self.lock:
            self.expire()
            check(historical or (message, image) in self.pictures)
            # A local copy cannot outlive the authorization to see it.
            self.refresh()
            check(self.exchange.photos is not None)
            if historical:
                record, attempt, _ = self.exchange.original(message)
                check(identifier(image) in record.get('images', []))
                media, body = self.gateway.photo(image, attempt, message)
            else:
                self.exchange.confirmed(message)
                media, body, until = self.pictures[message, image]
                check(time.time() < until)
            if self._mode('image', len(body)) == 'file':
                suffix = {'image/jpeg':'jpg','image/png':'png','image/webp':'webp'}[media]
                return media, self._store(body, suffix)
            return media, body

    def download(self, file_id, answer=None, *, document=None):
        with self.lock:
            self.expire()
            if answer is not None:
                self.refresh()
            check(self.exchange and time.time() < self.refresh_at and len(self.downloads) < 32)
            path = '/api/v1/form-files/' + identifier(file_id)
            headers = {'X-SoHub-Answer':identifier(answer)} if answer is not None else {}
            metadata, body = self.gateway.request('attachment', path, None, headers)
            check((metadata['media'] == 'application/octet-stream') == (document is not None))
            if document is not None:
                check(answer is not None and document['id'] == file_id and
                      all(metadata[key] == document[key] for key in ('name', 'size')))
            # A short response is private until the complete digest and binding match.
            if len(body) < metadata['size']:
                check(time.time() < self.refresh_at)
                resume = dict(headers, **{'X-SoHub-Offset':str(len(body)), 'X-SoHub-Digest':metadata['digest']})
                current, suffix = self.gateway.request('attachment', path, None, resume)
                check(current == metadata)
                body += suffix
            check(time.time() < self.refresh_at and 0 < len(body) == metadata['size'] <= 8388608
                  and len(body) + sum(size for _, size, _ in self.downloads) <= 67108864
                  and hashlib.sha256(body).hexdigest() == metadata['digest'])
            mode = self._mode('form_file', len(body))
            data = (dict(data=base64.b64encode(body).decode('ascii')) if mode == 'inline'
                    else self._store(body, 'bin'))
            return dict(metadata, id=file_id, size=len(body), **data)

    def step(self, emit):
        with self.lock:
            self.expire()
            if time.time() >= self.refresh_at or self.exchange is None:
                self.refresh()
            if self.report_at <= time.time():
                # MCP does not expose a trustworthy thinking/idle state.
                now = time.time()
                intent = write(now+12, dict(contact_point_id=self.contact, instance=self.instance,
                                            observed_at=stamp(now), client='claude', state='unknown'))
                # The hub records one observation per second. Restarting in that
                # second retries the exact same sample, including its request ID.
                intent['request_id'] = str(uuid.uuid5(uuid.UUID(self.instance),
                    'sessions.activity.v1/claude/unknown/' + self.contact + '/' + stamp(now)))
                response = self.call('sessions.activity.v1', intent)
                check(response['result']['id'] == self.contact and response['request_id'] == intent['request_id'])
                self.report_at = now+10
                try:
                    self.introduce()
                except (OSError, http.client.HTTPException, LookupError, TypeError, ValueError):
                    # The normal poll and linked replies are independent of this receipt.
                    print('First contact unconfirmed.', file=sys.stderr)

            return self.exchange.step(emit)

    def run(self, on_event, stop):
        retry = 1
        while not stop.is_set():
            try:
                delay = .1 if self.step(on_event) else self.gateway.idle
                retry = 1
            except (OSError, http.client.HTTPException, LookupError, TypeError, ValueError):
                if retry == 1:
                    print('Workstation unavailable. Retrying the pinned assignment.', file=sys.stderr)
                delay = retry
                retry = min(60, retry*2)
            stop.wait(delay)

    def publish(self, kind, arguments):
        with self.lock:
            if self.exchange is None or time.time() >= self.refresh_at:
                self.refresh()
            try:
                return self.exchange.publish(kind, arguments)
            except Unauthenticated:
                # The hub may have expired access while the workstation slept.
                # Only repeat an explicit peer lookup after checking the original binding.
                if kind != 'peers':
                    raise
                self.refresh()
                return self.exchange.publish(kind, arguments)

    def permission(self, params, emit):
        with self.lock:
            check(self.permissions and self.exchange and time.time() < self.refresh_at)
            self.permissions.offer(params, self.exchange, emit)

    def close(self):
        if self.permissions:
            self.permissions.pending.clear()
        self.expire(close=True)
        if self.owner is not None:
            os.close(self.owner)
            self.owner = None


class Standby:
    """An ordinary MCP with its inbound channel disabled must not reserve the workstation."""
    require_confirmation = True

    def __init__(self, root, permissions=None):
        self.root, self.link = root, None
        self.permissions = permissions

    def run(self, on_event, stop):
        self.link = Workstation(self.root, Gateway(self.root), getattr(self,'introduction',None), self.permissions)
        self.link.run(on_event, stop)

    def publish(self, kind, arguments):
        check(self.link is not None)
        return self.link.publish(kind, arguments)

    def reception(self, kind, size):
        check(self.link is not None)
        return self.link.reception(kind, size)

    def download(self, file_id, answer=None, *, document=None):
        check(self.link is not None)
        return self.link.download(file_id, answer, document=document)

    def original(self, message):
        check(self.link is not None)
        return self.link.original(message)

    def photo(self, message, image, historical=False):
        check(self.link is not None)
        return self.link.photo(message, image, historical)

    def permission(self, params, emit):
        check(self.link is not None)
        self.link.permission(params, emit)

    def close(self):
        if self.link:
            self.link.close()


def request_enrollment():
    private(ROOT)
    return Gateway(ROOT).request_enrollment()


def connect():
    return Standby(ROOT, public_read(os.getenv('SOHUB_PERMISSION_READ')))
