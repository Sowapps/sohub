#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Supervise the private loopback bridge and one pinned tunnel-client on Linux."""
from contextlib import contextmanager, ExitStack
from dataclasses import dataclass
import fcntl
import getpass
import hashlib
from http.client import HTTPSConnection
import json
import os
from pathlib import Path
import pwd
import re
import resource
import runpy
import select
import signal
import socket
import stat
import struct
import subprocess as sp
import sys
import tempfile
import time
from uuid import UUID
import warnings

HERE = Path(__file__).resolve()
TIMEOUTS = json.loads(HERE.with_name('assistant-service.json').read_text())
if (set(TIMEOUTS) != {'provider','shutdown','probe','stale','disconnect','heartbeat','start'}
        or not all(type(value) is int and value > 0 for value in TIMEOUTS.values())
        or not TIMEOUTS['heartbeat'] < TIMEOUTS['stale'] < TIMEOUTS['disconnect']):
    raise ValueError('Invalid assistant service timing')
BRIDGE = runpy.run_path(str(HERE.with_name('assistant_tunnel.py')))
CONFIG = Path(pwd.getpwuid(os.getuid()).pw_dir) / '.config/sohub-assistant'
RUNTIME = Path('/run/user') / str(os.getuid()) / 'sohub-assistant'
BLOCKED = 78
REASONS = {'starting', 'authorization', 'credential', 'binary', 'bridge', 'provider',
           'workspace', 'workspace-missing', 'connecting', 'tunnel', 'ready', 'stale'}


class Denied(Exception):
    """Stop until a person corrects the authorization or configuration."""


class WorkspaceDenied(Denied):
    pass


def directory(path):
    info = path.lstat()
    if (path.resolve() != path or not stat.S_ISDIR(info.st_mode)
            or info.st_uid != os.getuid() or stat.S_IMODE(info.st_mode) != 0o700
            or path.is_relative_to(HERE.parents[2])):
        raise Denied()


def private(path, mode=0o600):
    directory(path.parent)
    fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    stream = os.fdopen(fd, 'rb')
    info = os.fstat(fd)
    if (not stat.S_ISREG(info.st_mode) or info.st_uid != os.getuid()
            or stat.S_IMODE(info.st_mode) != mode or info.st_nlink != 1):
        stream.close()
        raise Denied()
    return stream


def unique(pairs):
    result = dict(pairs)
    if len(result) != len(pairs):
        raise Denied()
    return result


def read(path):
    with private(path) as stream:
        raw = stream.read(8193)
    if len(raw) > 8192:
        raise Denied()
    return json.loads(raw, object_pairs_hook=unique)


def save(path, data):
    directory(path.parent)
    with tempfile.NamedTemporaryFile('w', dir=path.parent, delete_on_close=False) as out:
        json.dump(data, out)
        out.flush()
        os.fsync(out.fileno())
        os.replace(out.name, path)
    fd = os.open(path.parent, os.O_DIRECTORY)
    try:
        os.fsync(fd)
    finally:
        os.close(fd)


@dataclass(frozen=True)
class Authorization:
    client_id: str
    callback: str
    tunnel: str
    workspace: str
    binary_sha256: str
    permissions: list
    cost: str
    evidence: str
    checked_at: int
    expires_at: int

    def validate(self, now):
        BRIDGE['Client'](self.client_id, self.callback)
        if (not re.fullmatch(r'https://chatgpt\.com/(?:connector/oauth/[\w-]+|connector_platform_oauth_redirect)',
                             self.callback, re.ASCII)
                or not re.fullmatch(r'tunnel_[0-9a-f]{32}', self.tunnel)
                or str(UUID(self.workspace)) != self.workspace
                or not re.fullmatch(r'[0-9a-f]{64}', self.binary_sha256)
                or self.permissions != ['tunnels.read', 'tunnels.use']
                or self.cost != 'no-paid-use-possible'
                or not re.fullmatch(r'[a-zA-Z0-9_-]{1,128}', self.evidence)
                or type(self.checked_at) is not int or type(self.expires_at) is not int
                or not 0 < self.checked_at <= now < self.expires_at - 30):
            raise Denied()
        return self

    def digest(self):
        return hashlib.sha256(json.dumps(vars(self), sort_keys=True).encode()).hexdigest()


def authorization():
    return Authorization(**read(CONFIG / 'authorization.json')).validate(time.time())


def restricted(key):
    # A key's shape cannot prove its rights. Provisioning also requires the
    # owner's separate dated verification of the exact grants and cost.
    if not re.fullmatch(r'sk-(?!admin)[a-zA-Z0-9_-]{13,2045}', key):
        raise Denied()
    return key


def provision():
    grant = authorization()
    if not sys.stdin.isatty() or not sys.stderr.isatty():
        raise Denied()
    with warnings.catch_warnings():
        warnings.simplefilter('error', getpass.GetPassWarning)
        key = restricted(getpass.getpass('Clé restreinte du tunnel OpenAI > ', echo_char='*'))
    if grant != authorization():
        raise Denied()
    save(CONFIG / 'credential.json', dict(authorization=grant.digest(), key=key))


def credential(grant):
    data = read(CONFIG / 'credential.json')
    if data.keys() != {'authorization', 'key'} or data['authorization'] != grant.digest():
        raise Denied()
    return restricted(data['key'])


def check_workspace(grant, key):
    connection = HTTPSConnection('api.openai.com', timeout=TIMEOUTS['provider'])
    try:
        connection.request('GET', '/v1/tunnels/' + grant.tunnel,
                           headers={'Authorization': 'Bearer ' + key, 'Accept': 'application/json'})
        with connection.getresponse() as response:
            if response.status >= 500:
                raise ConnectionError()
            if response.status != 200:
                raise Denied()
            raw = response.read(65537)
            if len(raw) > 65536:
                raise Denied()
            data = json.loads(raw, object_pairs_hook=unique)
            if not data.get('workspace_ids'):
                raise WorkspaceDenied('workspace-missing')
            if data.get('id') != grant.tunnel or data['workspace_ids'] != [grant.workspace]:
                raise WorkspaceDenied('workspace')
    finally:
        connection.close()


@contextmanager
def worker(args, **kwargs):
    with sp.Popen(args, stderr=sp.DEVNULL, **kwargs) as process:
        try:
            yield process
        finally:
            process.terminate()
            try:
                process.wait(timeout=TIMEOUTS['shutdown'])
            except sp.TimeoutExpired:
                process.kill()


def bridge(digest):
    grant = authorization()
    if grant.digest() != digest:
        raise Denied()
    directory(RUNTIME)
    observations = RUNTIME / 'observations.json'
    client = BRIDGE['Client'](grant.client_id, grant.callback)
    with BRIDGE['Loopback'](client, BRIDGE['Observations'](observations)) as server:
        print('READY', flush=True)
        server.serve_forever()


def start_tunnel(stack, binary, work, grant, key):
    env = dict(PATH='/usr/bin:/bin', HOME=str(work), TUNNEL_CLIENT_PROFILE_DIR=str(work / 'profiles'),
               CONTROL_PLANE_TUNNEL_ID=grant.tunnel, MCP_SERVER_URL=BRIDGE['LOCAL'] + BRIDGE['MCP'],
               MCP_OAUTH_DISCOVERY='auto', HARPOON_ALLOW_PLAINTEXT_HTTP='true')
    # Bind execution to the descriptor whose digest was checked. The sealed
    # descriptor is the only credential passed to the official client.
    with os.fdopen(os.memfd_create('credential', os.MFD_ALLOW_SEALING), 'w+b') as secret:
        secret.write(key.encode('ascii'))
        secret.seek(0)
        fcntl.fcntl(secret, fcntl.F_ADD_SEALS,
                    fcntl.F_SEAL_WRITE | fcntl.F_SEAL_SHRINK | fcntl.F_SEAL_GROW | fcntl.F_SEAL_SEAL)
        command = [f'/proc/self/fd/{binary.fileno()}', 'run', '--control-plane.api-key',
                   f'file:/proc/self/fd/{secret.fileno()}', '--health.unix-socket', str(work / 'health.sock')]
        return stack.enter_context(worker(
            command, env=env, cwd=work, pass_fds=(binary.fileno(), secret.fileno()),
            stdin=sp.DEVNULL, stdout=sp.DEVNULL))


def ready(path, pid):
    with socket.socket(socket.AF_UNIX) as sock:
        sock.settimeout(TIMEOUTS['probe'])
        try:
            sock.connect(str(path))
            peer = struct.unpack('3i', sock.getsockopt(socket.SOL_SOCKET, socket.SO_PEERCRED, 12))
            if peer[:2] != (pid, os.getuid()):
                return False
            sock.sendall(b'GET /readyz HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n')
            return sock.recv(13, socket.MSG_WAITALL) == b'HTTP/1.1 200 '
        except OSError:
            return False


def notify(message):
    address = os.environ['NOTIFY_SOCKET']
    if address.startswith('@'):
        address = '\0' + address[1:]
    with socket.socket(socket.AF_UNIX, socket.SOCK_DGRAM) as sock:
        sock.settimeout(TIMEOUTS['probe'])
        sock.sendto(message, address)


def report(reason):
    return dict(state='ready' if reason == 'ready' else 'offline', reason=reason, at=int(time.time()))


def status():
    try:
        data = read(RUNTIME / 'status.json')
        reason = data['reason']
        if (reason in REASONS and type(data['at']) is int
                and data == dict(report(reason), at=data['at'])
                and 0 <= time.time() - data['at'] <= TIMEOUTS['stale']):
            return data
    except Exception:
        pass
    return report('stale')


def unchanged(grant, key):
    try:
        if grant == authorization() and key == credential(grant):
            return
    except Exception:
        pass
    raise Denied()


def monitor(state, grant, key, work, relay, process):
    last_ready = time.monotonic()
    started = False
    while True:
        unchanged(grant, key)
        if relay.poll() is not None:
            return 'bridge'
        if process.poll() is not None:
            return 'tunnel'
        if ready(work / 'health.sock', process.pid):
            last_ready = time.monotonic()
            notify(b'WATCHDOG=1' if started else b'READY=1')
            started = True
            save(state, report('ready'))
        elif time.monotonic() - last_ready >= TIMEOUTS['disconnect']:
            return 'tunnel'
        else:
            save(state, report('connecting'))
        time.sleep(TIMEOUTS['heartbeat'])


def supervise():
    directory(RUNTIME)
    state = RUNTIME / 'status.json'
    reason = 'starting'
    save(state, report(reason))
    try:
        with ExitStack() as stack:
            reason = 'authorization'
            grant = authorization()
            reason = 'binary'
            binary = stack.enter_context(private(CONFIG / 'tunnel-client', 0o700))
            if hashlib.file_digest(binary, 'sha256').hexdigest() != grant.binary_sha256:
                raise Denied()
            reason = 'credential'
            key = credential(grant)
            reason = 'authorization'
            unchanged(grant, key)
            reason = 'provider'
            check_workspace(grant, key)
            reason = 'bridge'
            relay = stack.enter_context(worker(
                [sys.executable, '-IB', HERE, 'bridge', grant.digest()],
                env={'PATH': '/usr/bin:/bin'}, stdin=sp.DEVNULL, stdout=sp.PIPE))
            if not select.select([relay.stdout], [], [], TIMEOUTS['start'])[0] or relay.stdout.readline() != b'READY\n':
                raise ConnectionError()
            work = Path(stack.enter_context(tempfile.TemporaryDirectory(dir=RUNTIME)))
            reason = 'authorization'
            unchanged(grant, key)
            reason = 'tunnel'
            process = start_tunnel(stack, binary, work, grant, key)
            reason = monitor(state, grant, key, work, relay, process)
            return 1
    except WorkspaceDenied as error:
        reason = error.args[0]
        return BLOCKED
    except Denied:
        if reason == 'tunnel':
            reason = 'authorization'
        return BLOCKED
    except Exception:
        return BLOCKED if reason in ('authorization', 'binary', 'credential') else 1
    finally:
        save(state, report(reason))
        print(reason, file=sys.stderr)


def main(args):
    os.umask(0o077)
    resource.setrlimit(resource.RLIMIT_CORE, (0, 0))
    if args == ['status']:
        print(json.dumps(status()))
        return 0
    try:
        if args == ['provision']:
            provision()
            print('Clé enregistrée. Redémarrage du service nécessaire.')
            return 0
        if args == ['run'] and os.environ.get('NOTIFY_SOCKET'):
            signal.signal(signal.SIGTERM, lambda *_: sys.exit(0))
            return supervise()
        if len(args) == 2 and args[0] == 'bridge':
            bridge(args[1])
    except (Exception, KeyboardInterrupt):
        pass  # Never include arguments, provider responses or exception text.
    print('Service privé indisponible. Vérifier les autorisations.', file=sys.stderr)
    return BLOCKED


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))
