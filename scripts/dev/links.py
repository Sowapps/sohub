#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Own several independent scoped development links, one private profile and controller each.

Python never reads the screen or sends input. It only starts, watches and stops the existing PHP pipe.
"""
import fcntl
import io
import json
import os
from pathlib import Path
import re
import runpy
import signal
import stat
import subprocess as sp
import sys
import time
import uuid

supervise = runpy.run_path(str(Path(__file__).with_name('driver.py')))['supervise']

ROOT = Path(__file__).resolve().parents[2]
PRIVATE = ROOT / 'local/forge'
BASE = PRIVATE / 'links'
MAIN = PRIVATE / 'link.conf'
NAME = re.compile(r'[a-z0-9](?:[a-z0-9-]{0,30}[a-z0-9])?')
PANE = re.compile(r'%[0-9]+')
REQUIRED = {'client': str, 'binary': str, 'socket': str, 'pane': str, 'log': str, 'actor': str, 'org': str,
            'label': str, 'until': int, 'server': str, 'project': str}
CLIENTS = ('codex', 'claude')
WAITING = b'Waiting for device approval.'


def uuid_of(value):
    if not isinstance(value, str) or str(uuid.UUID(value)) != value:
        raise ValueError('Invalid UUID')
    return value


def label_of(value, limit):
    if not isinstance(value, str) or not 0 < len(value.encode()) <= limit or not value.isprintable() or value != value.strip():
        raise ValueError('Invalid label')
    return value


def owned(path, kind, mode=None):
    """Return the metadata of a non-symlink owned by this user without group or other access."""
    info = os.lstat(path)
    if (not kind(info.st_mode) or info.st_uid != os.getuid() or info.st_mode & 0o077
            or (mode is not None and stat.S_IMODE(info.st_mode) != mode)):
        raise ValueError('Private path required')
    return info


def profile_dir(name):
    if not NAME.fullmatch(name):
        raise ValueError('Invalid profile name')
    for directory in (PRIVATE, BASE, BASE / name):
        owned(directory, stat.S_ISDIR)
    # The tmux socket path must fit the kernel limit.
    if len(str(BASE / name / 'ctl.sock').encode()) > 100:
        raise ValueError('Profile path too long')
    return BASE / name


def load(name, expiry=True):
    """Return the validated profile. Every field is checked before any process is launched."""
    directory = profile_dir(name)
    path = directory / 'config.json'
    owned(path, stat.S_ISREG, 0o600)
    fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    with os.fdopen(fd, 'rb') as stream:
        info = os.fstat(fd)
        if not stat.S_ISREG(info.st_mode) or info.st_uid != os.getuid() or stat.S_IMODE(info.st_mode) != 0o600 or info.st_size > 8192:
            raise ValueError('Private configuration required')
        cfg = json.loads(stream.read())
    if not isinstance(cfg, dict) or not set(REQUIRED) <= set(cfg) <= set(REQUIRED) | {'bash_child'}:
        raise ValueError('Unexpected configuration fields')
    for key, kind in REQUIRED.items():
        if type(cfg[key]) is not kind:
            raise ValueError('Invalid configuration field')
    cfg.setdefault('bash_child', False)
    if type(cfg['bash_child']) is not bool:
        raise ValueError('Invalid configuration field')
    client, binary, socket, log = cfg['client'], Path(cfg['binary']), Path(cfg['socket']), Path(cfg['log'])
    if client not in CLIENTS or (cfg['bash_child'] and client != 'codex'):
        raise ValueError('Unsupported client or foreground')
    if not (binary.is_absolute() and binary.resolve() == binary and binary.is_file() and os.access(binary, os.X_OK)
            and (binary.name == client or (client == 'claude' and re.fullmatch(r'[0-9]+\.[0-9]+\.[0-9]+', binary.name)))
            and not binary.stat().st_mode & 0o022):
        raise ValueError('Invalid client executable')
    if not (socket.is_absolute() and socket.resolve() == socket and stat.S_ISSOCK(os.lstat(socket).st_mode)
            and os.lstat(socket).st_uid == os.getuid() and PANE.fullmatch(cfg['pane'])):
        raise ValueError('Invalid socket or pane')
    if not (log.is_absolute() and log.resolve() == log and stat.S_ISREG(os.lstat(log).st_mode)
            and os.lstat(log).st_uid == os.getuid()):
        raise ValueError('Invalid transcript')
    if client == 'codex':
        match = re.fullmatch(r'rollout-.+-([0-9a-f-]{36})\.jsonl', log.name)
    else:
        match = re.fullmatch(r'([0-9a-f-]{36})\.jsonl', log.name)
    if not match:
        raise ValueError('Invalid transcript name')
    uuid_of(match.group(1))
    uuid_of(cfg['actor'])
    uuid_of(cfg['org'])
    label_of(cfg['label'], 90)
    label_of(cfg['server'], 64)
    label_of(cfg['project'], 64)
    if any('/' in cfg[k] or chr(92) in cfg[k] for k in ('server','project')):
        raise ValueError('Use server and project labels only')
    now = time.time()
    if expiry and not now + 60 < cfg['until'] <= now + 86400:
        raise ValueError('Invalid or expired link')
    return cfg


def mux(name):
    return ['tmux', '-S', str(BASE / name / 'ctl.sock'), '-f', '/dev/null']


def session(name):
    return 'sohub-links-' + name


def active(name):
    return sp.run([*mux(name), 'has-session', '-t', '=' + session(name)], stderr=sp.DEVNULL).returncode == 0


def open_log(name):
    """A fresh private log. Never follows a link and never copies credentials."""
    fd = os.open(profile_dir(name) / 'link.log', os.O_WRONLY | os.O_CREAT | os.O_TRUNC | os.O_NOFOLLOW, 0o600)
    info = os.fstat(fd)
    if not stat.S_ISREG(info.st_mode) or info.st_uid != os.getuid():
        os.close(fd)
        raise ValueError('Private log required')
    os.fchmod(fd, 0o600)
    return os.fdopen(fd, 'wb', buffering=0)


def tail(name):
    fd = os.open(profile_dir(name) / 'link.log', os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    with os.fdopen(fd, 'rb') as stream:
        info = os.fstat(fd)
        if not stat.S_ISREG(info.st_mode) or info.st_uid != os.getuid() or info.st_mode & 0o077:
            raise ValueError('Private log required')
        stream.seek(max(0, info.st_size - 4096))
        return stream.read()


def state(name):
    if not active(name):
        return 'stopped'
    log = tail(name)
    # The most recent marker wins, so a later phase is never hidden by an earlier one.
    latest, current = -1, 'starting'
    for marker, text in ((b'Waiting for the web service to return.', 'service restarting'),
                         (b'Session registered.', 'registered'), (b'Reply confirmed.', 'registered'),
                         (b'Waiting for the original pane to resume.', 'waiting for pane'), (WAITING, 'waiting for approval')):
        position = log.rfind(marker)
        if position > latest:
            latest, current = position, text
    if overdue(name):
        current += '; deadline passed, controller still active'
    return current


def overdue(name):
    """True when the configured deadline is past. An unreadable profile never changes the reported state."""
    try:
        return load(name, expiry=False)['until'] <= time.time()
    except (ValueError, OSError):
        return False


def proc(pid):
    """Process fields indexed like proc(5), tolerant of any command name."""
    raw = Path('/proc', str(pid), 'stat').read_text()
    head, _, rest = raw.rpartition(')')
    return [head.split()[0], '(' + head.partition('(')[2] + ')', *rest.split()]


def identity(cfg):
    """Pin the pane, the exact client process and the transcript. Metadata only, never terminal content."""
    out = sp.check_output(['tmux', '-S', cfg['socket'], 'display-message', '-p', '-t', cfg['pane'],
                           '#{pid}|#{session_id}|#{pane_id}|#{pane_pid}|#{pane_dead}'],
                          cwd=ROOT, timeout=12, stderr=sp.DEVNULL, text=True).strip()
    server, owner, pane, pid, dead = out.split('|')
    if pane != cfg['pane'] or dead != '0' or not pid.isdigit():
        raise ValueError('Pane unavailable')
    leader = proc(pid)
    if cfg['bash_child']:
        if leader[1] != '(bash)' or leader[5] != pid or leader[7] == pid or not leader[7].isdigit():
            raise ValueError('Invalid leader')
        client = proc(leader[7])
        if (client[3] != pid or client[4] != leader[7] or client[5] != pid or client[6] != leader[6]
                or client[7] != leader[7]):
            raise ValueError('Unexpected foreground job')
        target = leader[7]
    else:
        client, target = leader, pid
    if Path('/proc', target, 'exe').resolve() != Path(cfg['binary']):
        raise ValueError('Unexpected client')
    endpoint, transcript = os.stat(cfg['socket']), os.stat(cfg['log'])
    return (server, owner, pane, pid, leader[21], target, client[21],
            endpoint.st_dev, endpoint.st_ino, transcript.st_dev, transcript.st_ino)


def monitor(cfg, pinned, messages):
    for attempt in range(3):
        try:
            if identity(cfg) != pinned:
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


def runtime(until):
    env = dict(PATH='/usr/local/bin:/usr/bin:/bin', HOME=str(Path.home()),
               DOCKER_HOST='unix:///run/user/%s/docker.sock' % os.getuid(), COMPOSE_DISABLE_ENV_FILE='1')
    compose = ['docker', 'compose', '--project-name', 'sohub', '--file', 'docker/compose.forge.yaml',
               '--env-file', 'local/forge/instance.env', 'exec', '-T', '--user', 'www-data', 'sohub']
    return compose, env, time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime(until))


def serve(name, *, renewal=(), expected=None, profile=None):
    cfg = load(name)
    if profile is not None and cfg != profile:
        raise ValueError("Renewal profile changed")
    pinned = identity(cfg)
    if expected is not None and pinned != expected:
        raise ValueError('Original client changed')
    directory = profile_dir(name)
    ledger = directory / 'ledger'
    if len(str(ledger).encode()) + 42 >= 108:
        raise ValueError('Profile path too long for publishing')
    ledger.mkdir(mode=0o700, exist_ok=True)
    owned(ledger, stat.S_ISDIR)
    compose, env, deadline = runtime(cfg['until'])
    offer_cmd = [*compose, 'php', 'scripts/offer.php', cfg['actor'], cfg['org'], cfg['label'], deadline, *renewal]
    host = dict(env, SOHUB_ORIGIN='https://sohub.forge.sowapps.com',
                SOHUB_MCP_ORIGIN='https://sohub-mcp.forge.sowapps.com', SOHUB_FORGE_LOOPBACK='1',
                SOHUB_SESSION_IMAGES='1', SOHUB_SESSION_SHARING='1', SOHUB_SESSION_OUTBOUND='1',
                SOHUB_SESSION_ACTIVITY='1', SOHUB_SESSION_SERVER=cfg['server'], SOHUB_SESSION_PROJECT=cfg['project'])
    if cfg['client'] == 'codex':
        host['SOHUB_SESSION_STEERING'] = '1'
    if cfg['bash_child']:
        host['SOHUB_CODEX_BASH_CHILD'] = '1'
    link = ['bash', '-ec', 'if [[ -f local/runtime/env.sh ]]; then source local/runtime/env.sh; fi; '
            'exec php scripts/link.php "$@"', 'sohub-link', cfg['client'], cfg['binary'], cfg['socket'],
            cfg['pane'], cfg['log'], str(ledger), cfg['label'], deadline]

    def stop(*_):
        raise SystemExit(0)

    signal.signal(signal.SIGHUP, stop)
    signal.signal(signal.SIGTERM, stop)
    def recheck():
        if cfg != load(name) or identity(cfg) != pinned:
            raise ValueError('Pending target changed')
        exclusive(name, cfg)

    with open_log(name) as messages:
        try:
            return supervise(offer_cmd, env, link, host, messages,
                             lambda: monitor(cfg, pinned, messages), recheck, cfg['until'])
        except (ValueError, OSError, sp.SubprocessError):
            return 1


def claims(endpoint, pane, log):
    """Identify a pane and a conversation by path, file identity and thread id, so aliases still collide."""
    found = {('pane', endpoint, pane), ('log', log)}
    try:
        info = os.stat(log)
        found.add(('inode', info.st_dev, info.st_ino))
    except OSError:
        pass
    thread = re.search(r'([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})\.jsonl$', log)
    if thread:
        found.add(('thread', thread.group(1)))
    return found


def exclusive(name, cfg):
    """Refuse a pane or conversation already driven by the main controller (dedicated link) or another profile."""
    mine = claims(cfg['socket'], cfg['pane'], cfg['log'])
    try:
        lines = MAIN.read_text().splitlines() if MAIN.is_file() and not MAIN.is_symlink() else []
    except OSError:
        lines = []
    if len(lines) >= 4:
        main = sp.run(['tmux', '-S', str(PRIVATE / 'link.sock'), 'has-session', '-t', '=sohub-link'],
                      stderr=sp.DEVNULL).returncode == 0
        if main and mine & claims(lines[1], lines[2], lines[3]):
            raise ValueError('Already bound by the main link')
    for other in sorted(os.listdir(BASE)):
        if other == name or not NAME.fullmatch(other) or not active(other):
            continue
        theirs = load(other, expiry=False)
        if mine & claims(theirs['socket'], theirs['pane'], theirs['log']):
            raise ValueError('Already bound by another profile')


def watching(name):
    return sp.run([*mux(name), 'has-session', '-t', '=' + session(name) + '-renew'],
                  stderr=sp.DEVNULL).returncode == 0


def renew(name, cfg, pinned, pair, eligible):
    # A proposal may outlive a service replacement, never its original client.
    while time.time() < cfg['until']:
        if not active(name) and cfg['until']-time.time() > 5:
            raise ValueError('Early retirement')
        monitor(cfg, pinned, io.BytesIO())
        remaining = cfg['until'] - time.time()
        time.sleep(min(15, max(0, remaining-5 if remaining > 5 else remaining)))
    for _ in range(30):
        if not active(name):
            break
        time.sleep(1)
    if active(name) or identity(cfg) != pinned or load(name, expiry=False) != cfg:
        raise ValueError('Expected the original retired session')
    eligible([cfg[k] for k in ('actor','org','label','until')], pair, closed=True)
    fd = os.open(BASE / '.lock', os.O_RDWR | os.O_CREAT | os.O_NOFOLLOW, 0o600)
    with os.fdopen(fd, 'w'):
        fcntl.flock(fd, fcntl.LOCK_EX)
        exclusive(name,cfg)
        if active(name) or load(name, expiry=False) != cfg or identity(cfg) != pinned:
            raise ValueError('Target changed')
        directory = profile_dir(name)
        pending = directory / str(uuid.uuid4())
        profile = dict(cfg,until=int(time.time())+86400)
        with pending.open('x') as out:
            json.dump(profile,out)
        sp.run([*mux(name),'rename-session','-t','='+session(name)+'-renew',session(name)],check=True)
        os.replace(pending,directory/'config.json')
    return serve(name,renewal=pair,expected=pinned,profile=profile)


def watch(name):
    cfg = load(name)
    if state(name) != 'registered':
        raise ValueError('Only a registered session can prepare renewal')
    pinned = identity(cfg)
    main = runpy.run_path(str(Path(__file__).with_name('forge-link.py')))
    pair = main['current_pair'](profile_dir(name)/'ledger')
    eligible = main['eligible']
    eligible([cfg[k] for k in ('actor','org','label','until')],pair)
    sp.run([*mux(name),'set-option','-t','='+session(name)+'-renew:', '@prepared','yes'], check=True)
    return renew(name,cfg,pinned,pair,eligible)


def schedule(name):
    profile_dir(name)
    if not active(name):
        raise ValueError('No active profile')
    target = session(name)+'-renew'
    if not watching(name):
        sp.run([*mux(name),'new-session','-d','-s',target,'-c',str(ROOT),
                sys.executable,'-IB',str(Path(__file__).resolve()),'_watch',name],check=True)
    for _ in range(48):
        if not watching(name):
            break
        if sp.run([*mux(name),'show-options','-qv','-t','='+target+':','@prepared'],
                  stderr=sp.DEVNULL,stdout=sp.PIPE).stdout.strip()==b'yes':
            print('One renewal proposal scheduled. Device approval required.')
            return 0
        time.sleep(.25)
    raise ValueError('Renewal unavailable')


def start(name):
    cfg = load(name)
    fd = os.open(BASE / '.lock', os.O_RDWR | os.O_CREAT | os.O_NOFOLLOW, 0o600)
    with os.fdopen(fd, 'w'):
        fcntl.flock(fd, fcntl.LOCK_EX)
        if active(name):
            return report(name)
        identity(cfg)
        exclusive(name, cfg)
        open_log(name).close()
        sp.run([*mux(name), 'new-session', '-d', '-s', session(name), '-c', str(ROOT),
                sys.executable, '-IB', str(Path(__file__).resolve()), '_serve', name], check=True)
    for _ in range(24):
        time.sleep(.5)
        if not active(name) or WAITING in tail(name) or b'Session registered.' in tail(name):
            break
    return report(name)


def report(name):
    current = state(name)
    if current == 'stopped':
        sys.exit('Link inactive.')
    print(current[0].upper() + current[1:] + '.')
    return 0


def stop(name):
    profile_dir(name)
    if watching(name):
        sp.run([*mux(name),'kill-session','-t','='+session(name)+'-renew'],check=True)
    if active(name):
        sp.run([*mux(name), 'kill-session', '-t', '=' + session(name)], check=True)
    return 0


def listing():
    # A missing directory is a first setup with zero profiles. Wrong type, owner or permissions still fail.
    try:
        owned(PRIVATE, stat.S_ISDIR)
        owned(BASE, stat.S_ISDIR)
    except FileNotFoundError:
        return 0
    for name in sorted(os.listdir(BASE)):
        if NAME.fullmatch(name):
            try:
                print(name, state(name), sep='\t')
            except (ValueError, OSError, sp.SubprocessError):
                print(name, 'invalid', sep='\t')
    return 0


def main():
    os.chdir(ROOT)
    os.umask(0o077)
    args = sys.argv[1:]
    if args == ['list']:
        return listing()
    if len(args) != 2 or args[0] not in ('start', 'stop', 'status', 'watch', '_watch', '_serve'):
        sys.exit('Usage: python3 -IB scripts/dev/links.py list|start NAME|status NAME|watch NAME|stop NAME')
    command, name = args
    if command == 'watch':
        return schedule(name)
    if command == '_watch':
        return watch(name)
    if command == 'start':
        return start(name)
    if command == 'stop':
        return stop(name)
    if command == 'status':
        profile_dir(name)
        return report(name)
    return serve(name)


if __name__ == '__main__':
    try:
        sys.exit(main())
    except (ValueError, OSError, sp.SubprocessError):
        sys.exit('Check the local configuration, process and private log.')
