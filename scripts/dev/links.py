#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Own several independent scoped development links, one private profile and controller each.

Python never reads the screen or sends input. It only starts, watches and stops the existing PHP pipe.
"""
import fcntl
import hashlib
import io
import json
import os
from pathlib import Path
import re
import runpy
import signal
import secrets
import shutil
import stat
import subprocess as sp
import sys
import time
import uuid

driver = runpy.run_path(str(Path(__file__).with_name('driver.py')))
supervise = driver['supervise']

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


def load(name, expiry=True, *, retired=False):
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
    if client not in CLIENTS:
        raise ValueError('Unsupported client')
    if not (retired and not os.path.lexists(binary)) and not (binary.is_absolute() and binary.resolve() == binary and binary.is_file() and os.access(binary, os.X_OK)
            and (binary.name == client or (client == 'claude' and re.fullmatch(r'[0-9]+\.[0-9]+\.[0-9]+', binary.name)))
            and not binary.stat().st_mode & 0o022):
        raise ValueError('Invalid client executable')
    if not (retired and not os.path.lexists(socket)) and not (socket.is_absolute() and socket.resolve() == socket and stat.S_ISSOCK(os.lstat(socket).st_mode)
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
    return sp.run([*mux(name), 'has-session', '-t', '=' + session(name)], stderr=sp.DEVNULL, timeout=4).returncode == 0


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
    for marker, text in ((b'Reconnecting the same session.', 'reconnecting'), (b'Waiting for the web service to return.', 'service restarting'),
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


def listening():
    rows = (row.split(None,7) for row in Path('/proc/net/unix').read_text(errors='surrogateescape').splitlines()[1:])
    return {row[7] for row in rows if len(row) == 8 and int(row[3],16) & 0x10000}


def sweep(ledger):
    """A relay that died leaves its socket. Beside the next one it would stop reloads, renewals and posts."""
    heard = listening()
    for item in ledger.glob('*.sock'):
        if str(item) not in heard and not item.is_symlink() and item.is_socket() and item.lstat().st_uid == os.getuid():
            item.unlink()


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
            if attempt:
                messages.write(b'Local supervisor probe recovered.\n')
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


def thread_key(cfg):
    """The same digest as the relay. It names a conversation without telling its identifier."""
    return hashlib.sha256(('sohub.thread.v1/%s/%s' % (cfg['client'],Path(cfg['log']).stem[-36:].lower())).encode()).hexdigest()


def orphan(name):
    """A relay whose supervisor was killed serves without surveillance. Its place is taken by the next one."""
    try:
        pid = relay(name)
    except ValueError:
        return
    os.kill(pid, signal.SIGKILL)
    for _ in range(40):
        if not Path('/proc', str(pid)).exists() or Path('/proc', str(pid), 'stat').read_text().rpartition(')')[2].split()[0] == 'Z':
            return
        time.sleep(.1)
    raise ValueError('Previous relay still running')


def remember(folder, cfg, pinned, recovering):
    """Only this process, transcript, socket, owner and deployment may resume."""
    target = folder/'target'
    data = json.dumps([pinned,{k:v for k,v in cfg.items() if k!='until'}],sort_keys=True).encode()
    if recovering:
        owned(target,stat.S_ISREG,0o600)
        if target.read_bytes() != data:
            raise ValueError('Recovery target changed')
        return
    pending = folder/'target.new'
    with os.fdopen(os.open(pending,os.O_WRONLY|os.O_CREAT|os.O_EXCL|os.O_NOFOLLOW,0o600),'wb') as out:
        out.write(data)
    os.replace(pending,target)


def serve(name, *, renewal=(), expected=None, profile=None, package=None, resume_turns=None, enrollment=None, following=False):
    cfg = load(name)
    if profile is not None and cfg != profile:
        raise ValueError("Renewal profile changed")
    pinned = identity(cfg)
    if expected is not None and pinned != expected:
        raise ValueError('Original client changed')
    def check_selection():
        if following and holder_target(name,cfg)!=(cfg,pinned):
            raise ValueError('Holder changed')
    check_selection()
    directory = profile_dir(name)
    ledger = directory / 'ledger'
    if len(str(ledger).encode()) + 42 >= 108:
        raise ValueError('Profile path too long for publishing')
    ledger.mkdir(mode=0o700, exist_ok=True)
    owned(ledger, stat.S_ISDIR)
    folder = None
    if package is None:
        if not renewal:
            try:
                folder = driver['vault'](name)
            except (OSError, ValueError):
                folder = None
        restoring = folder is not None and (folder/'frame').is_file()
        if following and (folder is None or restoring):
            raise ValueError('Cold continuation requires an empty recovery slot')
        if folder is not None:
            remember(folder,cfg,pinned,restoring)
        orphan(name)
        if restoring:
            package = driver['recall'](folder, ledger, cfg['until'])
            if not package or json.loads(package)['resume_thread'] != thread_key(cfg):
                raise ValueError('Recovery proof unavailable')
        sweep(ledger)
    kept = folder is not None and package is not None
    compose, env, deadline = runtime(cfg['until'])
    # A new offer names its conversation, so that the phone continues the same thread after a close.
    offer_cmd = [*compose, 'php', 'scripts/offer.php', cfg['actor'], cfg['org'], cfg['label'], deadline,
                 *(renewal or ('--continue-thread' if following else '--thread', thread_key(cfg)))]
    check_selection()
    if enrollment is not None:
        # A local migration can supply a one-time registration pipe. It may
        # only address its exact, still running client and never an active link.
        if (profile is None or expected is None or package or renewal or folder is None
                or resume_turns is not None or identity(cfg)!=expected):
            raise ValueError('Not a new registration on the selected client')
        offer_cmd = enrollment(cfg,pinned)
    host = dict(env, SOHUB_ORIGIN='https://sohub.forge.sowapps.com',
                SOHUB_MCP_ORIGIN='https://sohub-mcp.forge.sowapps.com', SOHUB_FORGE_LOOPBACK='1',
                SOHUB_SESSION_IMAGES='1', SOHUB_SESSION_SHARING='1', SOHUB_SESSION_OUTBOUND='1', SOHUB_SESSION_CAPTURE='1',
                SOHUB_AGENT_GUIDE=str(ROOT/'docs/agent.md'),
                SOHUB_SESSION_ACTIVITY='1', SOHUB_SESSION_SERVER=cfg['server'], SOHUB_SESSION_PROJECT=cfg['project'])
    host['SOHUB_SESSION_STEERING'] = '1'
    if package is not None:
        host['SOHUB_DRIVER_HANDOVER'] = '1'
    if cfg['bash_child']:
        host['SOHUB_CODEX_BASH_CHILD'] = '1'
    link = ['bash', '-ec', 'if [[ -f local/runtime/env.sh ]]; then source local/runtime/env.sh; fi; '
            'exec php scripts/link.php "$@"', 'sohub-link', cfg['client'], cfg['binary'], cfg['socket'],
            cfg['pane'], cfg['log'], str(ledger), cfg['label'], deadline]

    def stop(*_):
        if folder is not None and (folder/'frame').is_file():
            raise driver['Interrupted'](0)
        raise SystemExit(0)

    signal.signal(signal.SIGHUP, stop)
    signal.signal(signal.SIGTERM, stop)
    def recheck():
        if following and not (folder/'frame').is_file():
            check_selection()
        if cfg != load(name, expiry=False):
            raise ValueError('Profile changed')
        try:
            # A replacement must pass the same bounded identity check as a
            # running relay. A proven mismatch is never retried.
            monitor(cfg, pinned, messages)
        except (OSError,ValueError,sp.SubprocessError):
            if folder and (folder/'frame').is_file():
                raise driver['Interrupted'](0)
            raise
        if cfg != load(name, expiry=False):
            raise ValueError('Profile changed during target check')
        exclusive(name, cfg, recovering=True)

    def observe():
        if following and not (folder/'frame').is_file():
            check_selection()
        try:
            monitor(cfg, pinned, messages)
        except (OSError, ValueError, sp.SubprocessError):
            if folder and (folder/'frame').is_file():
                raise driver['Interrupted'](0)
            raise

    def extend(previous, packet):
        renewed = driver['renew_lease'](compose,env,directory/'config.json',recheck,previous,packet)
        if renewed:
            cfg['until'] = renewed
        return renewed

    with open_log(name) as messages:
        try:
            options = {} if package is None else {'package': package}
            if folder is not None:
                options['folder'] = folder
            code = supervise(offer_cmd, env, link, host, messages,
                             observe, recheck, cfg['until'], renew=extend, resume_turns=resume_turns,
                             wake=([*compose, 'php', 'scripts/delivery-wake.php'], cfg['org']), **options)
            if kept and code:
                messages.write(b'Recovery refused. No new enrollment offered.\n')
            return code
        except (ValueError, OSError, sp.SubprocessError) as error:
            # Never stop in silence: the reason stays in the private log.
            messages.write(('Supervisor stopped. %s.\n' % (error if type(error) is ValueError else type(error).__name__)).encode())
            messages.flush()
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


def exclusive(name, cfg, recovering=False):
    """Refuse a pane or conversation already driven by the main controller (dedicated link) or another profile.

    A new link needs every other profile to be readable. A link that recovers already owns its client process, so a
    neighbour written by newer code must not end it."""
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
        try:
            theirs = load(other, expiry=False)
        except (ValueError, OSError):
            if recovering:
                continue
            raise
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


def handover(name, apply=False, completed=False):
    # Replacing the observer never changes the terminal, the deadline or the selected user.
    cfg = load(name)
    pinned = identity(cfg)
    main = runpy.run_path(str(Path(__file__).with_name('forge-link.py')))
    proof = runpy.run_path(str(Path(__file__).with_name('queued.py')))['proof']
    ledger = profile_dir(name)/'ledger'
    if state(name) != 'registered':
        raise ValueError('Expected an active profile')
    exclusive(name,cfg)
    if completed:
        if cfg['client'] != 'codex' or not cfg['bash_child']:
            raise ValueError('Expected a pinned Codex shell profile')
        pin, line = main['completed_receipt'](ledger,cfg['log']), None
    else:
        pin, line = proof(cfg,ledger,main)
    compose, env, deadline = runtime(cfg['until'])
    pin.update(guide=str(ROOT/'docs/agent.md'),actor=cfg['actor'], org=cfg['org'], label=cfg['label'], deadline=deadline)
    if load(name) != cfg or identity(cfg) != pinned or not active(name):
        raise ValueError('Changed target')
    result = sp.run([*compose,'php','scripts/refresh.php','apply' if apply else 'check'],
                    env=env, input=json.dumps(pin).encode()+b'\n', stdout=sp.PIPE, stderr=sp.DEVNULL,
                    timeout=15, check=True)
    response = json.loads(result.stdout)
    if not apply:
        if response != {'ready': True}:
            raise ValueError('Unexpected check result')
        print('Pinned session ready for maintenance.')
        return 0
    package = json.dumps(dict(pin,line=line,**response),ensure_ascii=False).encode()+b'\n'
    for _ in range(120):
        if not active(name):
            break
        time.sleep(.25)
    if active(name) or identity(cfg) != pinned or load(name) != cfg:
        raise ValueError('Previous driver did not retire safely')
    exclusive(name,cfg)
    sp.run([*mux(name),'rename-session','-t','='+session(name)+'-update',session(name)],check=True)
    return serve(name,profile=cfg,expected=pinned,package=package)


def upgrade(name, command):
    sp.run([sys.executable,'-IB','scripts/dev/authority.py','continuity'],check=True)
    completed = command.endswith('completed')
    if command.startswith('_'):
        return handover(name,True,completed)
    handover(name,completed=completed)
    if command.startswith('check-'):
        return 0
    target = session(name)+'-update'
    ledger = profile_dir(name)/'ledger'
    original, = ledger.glob('*.sock')
    before = os.stat(original).st_ctime_ns
    sp.run([*mux(name),'new-session','-d','-s',target,'-c',str(ROOT),
            sys.executable,'-IB',str(Path(__file__).resolve()),'_completed' if completed else '_upgrade',name],check=True)
    for _ in range(160):
        time.sleep(.25)
        if active(name) and original.is_socket() and original.stat().st_ctime_ns!=before and state(name)=='registered':
            print('New driver observing the same publisher.')
            return 0
    raise ValueError('Inspect registration before retrying')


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


def resume(name, expected=None, *, check_only=False):
    """Unfile a registered session on explicit resume, never on a background restart."""
    if name is None:
        main = runpy.run_path(str(ROOT/'scripts/dev/forge-link.py'))
        probe = main['CHECKS']
        def current():
            if not main['active']():
                raise ValueError('No live registration')
            pin = probe['check_target'](allow_paused=True)
            _, _, _, log, actor, org, _, until = probe['binding']()
            return pin, dict(client='codex', log=log, actor=actor, org=org, until=until)
        ledger = PRIVATE/'ledger'
    else:
        def current():
            config = load(name)
            if state(name) != 'registered':
                raise ValueError('No live registration')
            return identity(config), config
        ledger = profile_dir(name)/'ledger'
    pinned, cfg = current()
    if expected is not None and pinned != expected:
        raise ValueError('Client replaced')
    owned(ledger, stat.S_ISDIR)
    heard = listening()
    endpoint, = [p for p in ledger.glob('*.sock') if str(p) in heard]
    owned(endpoint, stat.S_ISSOCK)
    contact = uuid_of(endpoint.stem)
    compose, env, _ = runtime(cfg['until'])
    if current() != (pinned, cfg) or str(endpoint) not in listening():
        raise ValueError('Session changed')
    command = [*compose, 'php', 'scripts/resume.php', cfg['actor'], cfg['org'], contact, thread_key(cfg)]
    if check_only:
        command.append('--check')
    return sp.run(command,
                  env=env, cwd=ROOT, stdin=sp.DEVNULL, timeout=15).returncode


def start(name, *, following=False):
    fd = os.open(BASE / '.lock', os.O_RDWR | os.O_CREAT | os.O_NOFOLLOW, 0o600)
    with os.fdopen(fd, 'w'):
        fcntl.flock(fd, fcntl.LOCK_EX)
        if active(name):
            return report(name)
        if following:
            prepare_holder(name)
        cfg = load(name)
        identity(cfg)
        exclusive(name, cfg)
        open_log(name).close()
        sp.run([*mux(name), 'new-session', '-d', '-s', session(name), '-c', str(ROOT),
                sys.executable, '-IB', str(Path(__file__).resolve()), '_follow' if following else '_serve', name], check=True)
    for _ in range(24):
        time.sleep(.5)
        if not active(name) or WAITING in tail(name) or b'Session registered.' in tail(name):
            break
    return report(name)


def relay(name):
    """The single PHP link process of this profile, found by its exact ledger argument."""
    ledger = str(profile_dir(name)/'ledger').encode()
    found = []
    for item in Path('/proc').glob('[0-9]*'):
        try:
            args = (item/'cmdline').read_bytes().split(b'\0')
            if b'scripts/link.php' in args and ledger in args and item.stat().st_uid == os.getuid():
                found.append(int(item.name))
        except OSError:
            continue
    if len(found) != 1:
        raise ValueError('Expected one relay')
    return found[0]


def typing(item):
    """A submission recorded a moment ago, or one still without its outcome."""
    info = item.lstat()
    if (re.fullmatch(r'[0-9a-f]{64}\.plan', item.name) and stat.S_ISREG(info.st_mode)
            and info.st_uid == os.getuid() and info.st_size == 0):
        return False
    age = time.time()-info.st_mtime
    if age < 5:
        return True
    try:
        return age < 180 and json.loads(item.read_bytes().splitlines()[-1]).get('state') == 'unknown'
    except (OSError, ValueError, IndexError, AttributeError):
        return age < 180


def outdated(started, root=ROOT):
    """True when a file loaded by the relay changed after that process started."""
    files = [root/'scripts/link.php', *(root/'src/Link').glob('*.php'), *(root/'src/Protocol').glob('*.php')]
    return max(item.stat().st_mtime for item in files) > started


def relay_age(pid):
    ticks = int(Path('/proc', str(pid), 'stat').read_text().rpartition(')')[2].split()[19])
    boot = next(int(line.split()[1]) for line in Path('/proc/stat').read_text().splitlines() if line.startswith('btime'))
    return boot + ticks/os.sysconf('SC_CLK_TCK')


def reload(name):
    """Load the current relay code. The supervisor recovers the same pairing after an interruption.

    A normal termination would close the pairing. Never send one here."""
    sp.run([sys.executable, '-IB', 'scripts/dev/authority.py', 'mobile'], check=True)
    if state(name) != 'registered':
        raise ValueError('Expected a registered profile')
    ledger = profile_dir(name)/'ledger'
    if any(typing(item) for item in ledger.iterdir() if not item.name.endswith('.sock')):
        raise ValueError('A submission is recent. Try again in a few seconds')
    original, = ledger.glob('*.sock')
    before, old = original.stat().st_ctime_ns, relay(name)
    # Pin this relay process, so a recycled PID cannot select another job.
    inspector = runpy.run_path(str(Path(__file__).with_name('relay-check.py')))
    handle = os.pidfd_open(old)
    try:
        diagnostic = inspector['inspect'](name)
        if (not diagnostic['ready_for_reload'] or relay(name) != old
                or original.stat().st_ctime_ns != before):
            raise ValueError('Reload refused. Run the relay diagnostic.')
        cfg = load(name)
        if resume(name, identity(cfg), check_only=True) or load(name) != cfg or relay(name) != old:
            raise ValueError('Live owner or session mismatch')
        if any(typing(item) for item in ledger.iterdir() if not item.name.endswith('.sock')):
            raise ValueError('A submission began during the check')
        signal.pidfd_send_signal(handle, signal.SIGKILL)
    finally:
        os.close(handle)
    for _ in range(120):
        time.sleep(.5)
        try:
            if (relay(name) != old and list(ledger.glob('*.sock')) == [original]
                    and original.stat().st_ctime_ns != before and state(name) == 'registered'):
                print('Relay reloaded. Same contact and pairing.')
                return 0
        except (ValueError, OSError):
            continue
    raise ValueError('Relay not recovered. Inspect its log before any other action')


def report(name):
    current = state(name)
    if current == 'stopped':
        sys.exit('Link inactive.')
    print(current[0].upper() + current[1:] + '.')
    return 0


def stop(name):
    directory = profile_dir(name)
    with (BASE/'.lock').open('a') as guard:
        fcntl.flock(guard,fcntl.LOCK_EX)
        (directory/'follow.json').unlink(missing_ok=True)
    if watching(name):
        sp.run([*mux(name),'kill-session','-t','='+session(name)+'-renew'],check=True)
    # A deliberate stop leaves nothing to resume, neither before the supervisor ends nor after its last write.
    folder = Path('/run/user')/str(os.getuid())/'sohub-links'/name
    # Ask the exact relay to retire before closing its tmux supervisor.
    # An interrupted supervisor may already be gone while the child is alive.
    try:
        child = relay(name)
    except ValueError:
        child = None
    if child is not None:
        handle = os.pidfd_open(child)
        try:
            if relay(name)!=child:
                raise ValueError('Changed relay')
            driver['forget'](folder)
            signal.pidfd_send_signal(handle,signal.SIGINT)
            for _ in range(40):
                try:
                    if relay(name)!=child:
                        raise ValueError('Replaced relay')
                except ValueError:
                    break
                time.sleep(.25)
            else:
                raise ValueError('Relay still active')
        finally:
            os.close(handle)
    driver['forget'](folder)
    if active(name):
        sp.run([*mux(name), 'kill-session', '-t', '=' + session(name)], check=True)
        for _ in range(80):
            try:
                relay(name)
            except ValueError:
                break
            time.sleep(.25)
        driver['forget'](folder)
    return 0


def profiles():
    return [name for name in sorted(os.listdir(BASE)) if NAME.fullmatch(name) and (BASE/name).is_dir()]


def launch(name):
    return sp.run([sys.executable, '-IB', str(Path(__file__).resolve()), 'start', name], stdin=sp.DEVNULL,
                  stdout=sp.DEVNULL, stderr=sp.DEVNULL, timeout=60).returncode == 0


def rotate(name, folder, cfg, pinned):
    """Resume past a technical deadline. Preserve a lost response for the identical retry."""
    pending = folder/'rotation'
    path = profile_dir(name)/'config.json'
    ledger = path.parent/'ledger'
    before = path.read_bytes()
    frame = folder/'frame'
    owned(frame,stat.S_ISREG,0o600)
    original = frame.read_bytes()
    data = json.loads(original)
    if data['resume_thread'] != thread_key(cfg):
        raise ValueError('Different thread')
    def verify():
        if (active(name) or identity(cfg)!=pinned or load(name,expiry=False)!=cfg
                or str(ledger/(data['contact']+'.sock')) in listening()
                or frame.read_bytes()!=original or path.read_bytes()!=before):
            raise ValueError('Recovery owner changed')
        exclusive(name,cfg,recovering=True)
        remember(folder,cfg,pinned,True)
    verify()
    if pending.exists():
        owned(pending,stat.S_ISREG,0o600)
        request = json.loads(pending.read_bytes())
        if request['contact']!=data['contact'] or request['resume_thread']!=data['resume_thread']:
            raise ValueError('Different recovery')
    else:
        packet = driver['checkpoint'](original,ledger,cfg['until'])
        if not packet:
            raise ValueError('No verified recovery frame')
        request = dict(json.loads(packet),actor=cfg['actor'],org=cfg['org'],label=cfg['label'],
                       new_host='sh_'+secrets.token_hex(32),new_session='sh_'+secrets.token_hex(32),
                       until=int(time.time())+86340)
        driver['keep'](folder,json.dumps(request).encode(),'rotation')
    compose, env, _ = runtime(0)
    if request['until'] <= time.time()+60:
        # A long outage can outlive even the proposed replacement. Resolve
        # which pair the server holds before proposing another rotation.
        result = sp.run([*compose,'php','scripts/lease.php','resolve'],env=env,input=json.dumps(request).encode()+b'\n',
                        capture_output=True,timeout=15)
        if result.returncode or result.stdout not in (b'old\n',b'new\n'):
            return False
        verify()
        if result.stdout==b'new\n':
            request.update(host=request['new_host'],session=request['new_session'],
                           deadline=time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime(request['until'])))
        request.update(new_host='sh_'+secrets.token_hex(32),new_session='sh_'+secrets.token_hex(32),until=int(time.time())+86340)
        driver['keep'](folder,json.dumps(request).encode(),'rotation')
    result = sp.run([*compose,'php','scripts/lease.php','restart'],env=env,input=json.dumps(request).encode()+b'\n',
                    capture_output=True,timeout=15)
    until = request['until']
    if result.returncode or result.stdout != f'{until}\n'.encode():
        return False
    verify()
    revised = dict(data,host=request['new_host'],session=request['new_session'],
                   deadline=time.strftime('%Y-%m-%dT%H:%M:%SZ',time.gmtime(until)))
    driver['keep'](folder,json.dumps(revised).encode()+b'\n')
    tmp = path.with_name(str(uuid.uuid4()))
    with os.fdopen(os.open(tmp,os.O_WRONLY|os.O_CREAT|os.O_EXCL,0o600),'w') as stream:
        json.dump(dict(cfg,until=until),stream)
        stream.flush()
        os.fsync(stream.fileno())
    if path.read_bytes()!=before or identity(cfg)!=pinned:
        raise ValueError('Profile changed')
    os.replace(tmp,path)
    pending.unlink()
    return True


def launcher(directory):
    """Only the project operator sets the project directory and code. Neither comes from a message."""
    location = directory/'launcher.json'
    if not os.path.lexists(location):
        return None
    owned(location,stat.S_ISREG,0o600)
    spec = json.loads(location.read_bytes())
    base = Path(spec['root'])
    code = spec['code']
    if (set(spec)!={'root','code'} or not re.fullmatch('[a-zA-Z0-9_-]{1,20}',code)
            or base.resolve()!=base or not base.is_dir() or base.parent!=ROOT.parent):
        raise ValueError('Invalid launcher selection')
    return base,code


def managed_terminal(directory):
    spec = launcher(directory)
    return locate(*spec) if spec else None


def locate(base,code):
    reply = sp.check_output(['forge','agent','where',code],cwd=base,text=True,timeout=15,stderr=sp.DEVNULL)
    lines = reply.splitlines()
    fields = dict(line.split('=',1) for line in lines)
    if (len(lines)!=4 or set(fields)!={'socket','session','pane','pid'} or fields['session']!=base.name+'/'+code
            or not fields['pid'].isdigit() or not PANE.fullmatch(fields['pane'])):
        raise ValueError('Unexpected launcher response')
    socket = Path(fields['socket'])
    if (socket.resolve()!=socket or socket.lstat().st_uid!=os.getuid() or not stat.S_ISSOCK(socket.lstat().st_mode)
            or Path('/proc',fields['pid'],'cwd').resolve()!=base):
        raise ValueError('Different terminal owner')
    return fields['socket'], fields['pane'], fields['pid']


def resumed_client(cfg, previous, rows, endpoint=None, *, bound_log=None):
    """Match one explicit resume on the original server. A label, cwd or pane alone is never evidence."""
    if previous is None:
        if not endpoint or not bound_log:
            raise ValueError('Missing holder selection')
    elif len(previous) != 11 or Path('/proc',previous[5]).exists():
        raise ValueError('Previous client still present')
    log = Path(cfg['log'])
    thread = log.stem[-36:]
    probe = runpy.run_path(str(ROOT/'scripts/dev/diagnose.py'))
    installed = shutil.which(cfg['client'])
    binaries = {cfg['binary']}
    if installed:
        binary = Path(installed).resolve()
        if (binary.is_file() and binary.stat().st_uid in (0, os.getuid()) and not binary.stat().st_mode & 0o022
                and (binary.name == cfg['client'] or (cfg['client']=='claude' and re.fullmatch(r'[0-9]+\.[0-9]+\.[0-9]+',binary.name)))):
            binaries.add(str(binary))
    candidates = []
    for line in rows:
        pane, pid, dead, sync = line.split('|')
        if not PANE.fullmatch(pane) or not pid.isdigit() or (dead,sync)!=('0','0'):
            continue
        try:
            shell = proc(pid)[1]=='(bash)'
            foreground = proc(pid)[7] if shell else pid
            binary = str(Path('/proc',foreground,'exe').resolve())
            if binary not in binaries:
                continue
            proposed = dict(cfg,pane=pane,binary=binary,bash_child=shell)
            if endpoint:
                proposed['socket'] = endpoint[0]
            pin = identity(proposed)
            if pin[9:]!=(bound_log if previous is None else tuple(previous[9:])):
                continue
            if endpoint and (pin[2],pin[5])!=endpoint[1:]:
                continue
            if not endpoint and (pin[0]!=previous[0] or pin[7:9]!=tuple(previous[7:9])):
                continue
            process = Path('/proc',pin[5])
            args = (process/'cmdline').read_bytes().split(b'\0')
            flags = (b'resume',) if cfg['client']=='codex' else (b'--resume', b'-r', b'--session-id')
            if thread.encode() not in args or not any(arg in flags for arg in args):
                continue
            if cfg['client']=='codex':
                if not probe['belongs_to_root'](log,probe['rollout_files'](process/'fd')):
                    continue
            elif (any(arg.split(b'=')[0]==b'--fork-session' for arg in args)
                  or [b for a,b in zip(args,args[1:]) if a in flags] != [thread.encode()]):
                continue
            candidates.append((proposed,pin))
        except (OSError,ValueError,sp.SubprocessError):
            continue
    candidate, = candidates
    return candidate


def holder_policy(directory, cfg):
    """Local opt-in for one existing binding. No selection from the phone or a display label."""
    project, code = launcher(directory) or (None,None)
    if code != 'ADP':
        raise ValueError('Expected a managed project lead')
    home = project/'local/supervisor'
    owned(home,stat.S_ISDIR)
    bound = home/('thread' if cfg['client']=='codex' else 'claude-lead.json')
    owned(bound,stat.S_ISREG)
    thread = (bound.read_text().strip() if cfg['client']=='codex'
              else json.loads(bound.read_bytes())['thread'])
    log = Path(cfg['log'])
    if home.resolve()!=home or uuid_of(thread)!=log.stem[-36:]:
        raise ValueError('Different lead conversation')
    info = log.stat()
    scope = {k:v for k,v in cfg.items() if k not in ('until','pane','bash_child','socket','binary')}
    return dict(project=str(project), scope=scope, log=[info.st_dev,info.st_ino])


def enable_holder(name):
    directory = profile_dir(name)
    policy = holder_policy(directory,load(name,expiry=False,retired=True))
    with (directory/'follow.json').open('x') as out:
        json.dump(policy,out)


def holder_target(name, cfg):
    directory = profile_dir(name)
    owned(directory/'follow.json',stat.S_ISREG,0o600)
    policy = holder_policy(directory,cfg)
    if json.loads((directory/'follow.json').read_bytes())!=policy:
        raise ValueError('Profile changed')
    choice = Path(policy['project'])/'local/supervisor/holder'
    owned(choice,stat.S_ISREG)
    if choice.read_text().strip()!=cfg['client']+' '+Path(cfg['log']).stem[-36:]:
        return None
    endpoint = managed_terminal(directory)
    if not endpoint:
        raise ValueError('Missing launcher')
    rows = sp.check_output(['tmux','-S',endpoint[0],'list-panes','-a','-F',
        '#{pane_id}|#{pane_pid}|#{pane_dead}|#{synchronize-panes}'],text=True,timeout=12).splitlines()
    return resumed_client(cfg,None,rows,endpoint,bound_log=tuple(policy['log']))


def prepare_holder(name):
    """Under the controller lock. Validate again before publishing the replacement endpoint."""
    directory = profile_dir(name)
    cfg = load(name,expiry=False,retired=True)
    candidate = holder_target(name,cfg)
    if not candidate or (driver['vault'](name)/'frame').exists():
        raise ValueError('Not a cold continuation')
    proposed,pin = candidate
    if any(str(p) in listening() for p in (directory/'ledger').glob('*.sock')):
        raise ValueError('Publisher still active')
    exclusive(name,proposed)
    pending = directory/str(uuid.uuid4())
    try:
        with pending.open('x') as stream:
            json.dump(dict(proposed,until=int(time.time())+86390),stream)
        if load(name,expiry=False,retired=True)!=cfg or holder_target(name,cfg)!=candidate:
            raise ValueError('Lead changed during handover')
        os.replace(pending,directory/'config.json')
    finally:
        pending.unlink(missing_ok=True)


def follow_resume(name, folder, cfg):
    """Recheck a dead foreground process before moving only its local endpoint."""
    with (BASE/'.lock').open('rb') as guard:
        fcntl.flock(guard,fcntl.LOCK_EX|fcntl.LOCK_NB)
        target = folder/'target'
        owned(target,stat.S_ISREG,0o600)
        previous, profile = json.loads(target.read_bytes())
        # Both endpoints may differ after an interrupted config/target update.
        # Always prove the replacement again from the original immutable scope.
        immutable = lambda item: {k:v for k,v in item.items() if k not in ('until','pane','bash_child','socket','binary')}
        if immutable(profile)!=immutable(cfg) or active(name):
            raise ValueError('Changed profile')
        ledger = profile_dir(name)/'ledger'
        if any(str(p) in listening() for p in ledger.glob('*.sock')):
            raise ValueError('Publisher still active')
        if (folder/'rotation').exists() or not (folder/'frame').is_file():
            raise ValueError('Incomplete pairing')
        owned(folder/'frame',stat.S_ISREG,0o600)
        if json.loads((folder/'frame').read_bytes())['resume_thread'] != thread_key(cfg):
            raise ValueError('Different conversation')
        endpoint = managed_terminal(profile_dir(name))
        server = endpoint[0] if endpoint else profile['socket']
        rows = sp.check_output(['tmux','-S',server,'list-panes','-a','-F',
            '#{pane_id}|#{pane_pid}|#{pane_dead}|#{synchronize-panes}'],text=True,timeout=12).splitlines()
        original = dict(profile,until=cfg['until'])
        proposed, pin = resumed_client(original,previous,rows,endpoint)
        if cfg not in (original,proposed):
            raise ValueError('Unrelated endpoint')
        exclusive(name,proposed)
        path = profile_dir(name)/'config.json'
        pending = path.with_name(str(uuid.uuid4()))
        try:
            with os.fdopen(os.open(pending,os.O_WRONLY|os.O_CREAT|os.O_EXCL,0o600),'w') as stream:
                json.dump(proposed,stream)
            if (load(name,expiry=False,retired=True)!=cfg or active(name) or identity(proposed)!=pin
                    or not (folder/'frame').is_file()):
                raise ValueError('Replaced before adoption')
            remember(folder,original,tuple(previous),True)
            if managed_terminal(profile_dir(name))!=endpoint:
                raise ValueError('Launcher changed')
            os.replace(pending,path)
            (folder/'target.new').unlink(missing_ok=True)
            remember(folder,proposed,pin,False)
        finally:
            pending.unlink(missing_ok=True)
        return proposed,pin


def recover(name):
    """Resume the pinned live client only. Failed checks never create an offer."""
    if active(name):
        return False
    folder = Path('/run/user')/str(os.getuid())/'sohub-links'/name
    follow = (BASE/name/'follow.json').is_file()
    if follow and not holder_target(name,load(name,expiry=False,retired=True)):
        return False
    if not (folder/'frame').is_file():
        if not follow:
            return False
        return start(name,following=True)==0
    if folder != driver['vault'](name):
        raise ValueError('Unexpected recovery folder')
    try:
        cfg = load(name,expiry=False)
        pinned = identity(cfg)
        remember(folder,cfg,pinned,True)
    except (OSError,ValueError,sp.CalledProcessError):
        cfg = load(name,expiry=False,retired=True)
        cfg,pinned = follow_resume(name,folder,cfg)
    if not (folder/'rotation').exists():
        # A live renewal writes the profile first and the memory frame second.
        # Complete just that exact eight-hour step if the process died between them.
        owned(folder/'frame',stat.S_ISREG,0o600)
        raw = (folder/'frame').read_bytes()
        expected = time.strftime('%Y-%m-%dT%H:%M:%SZ',time.gmtime(cfg['until']))
        if json.loads(raw)['deadline'] != expected:
            if not driver['checkpoint'](raw,profile_dir(name)/'ledger',cfg['until']-28800):
                raise ValueError('Unrelated recovery deadline')
            driver['keep'](folder,json.dumps(dict(json.loads(raw),deadline=expected)).encode()+b'\n')
    if cfg['until']<=time.time()+60 or (folder/'rotation').exists():
        if not rotate(name,folder,cfg,pinned):
            return False
    return launch(name)


def reopen(threads):
    """Conversations that their owner asked for on the phone. Only a client that still runs here is offered again."""
    opened = []
    for name in profiles():
        try:
            if active(name):
                continue
            cfg = load(name, expiry=False)
            if thread_key(cfg) not in threads:
                continue
            if os.path.lexists(profile_dir(name)/'follow.json'):
                if recover(name):
                    opened.append(name)
                continue
            # A request from a waking phone must not overwrite an in-flight recovery deadline.
            if (Path('/run/user')/str(os.getuid())/'sohub-links'/name/'frame').is_file():
                if recover(name):
                    opened.append(name)
                continue
            pinned = identity(cfg)
            exclusive(name, cfg)
            path = profile_dir(name)/'config.json'
            pending = path.with_name(str(uuid.uuid4()))
            with open(os.open(pending, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600), 'w') as out:
                json.dump(dict(cfg, until=int(time.time())+86000), out, ensure_ascii=False, indent=2)
            if identity(cfg) != pinned or load(name, expiry=False) != cfg:
                pending.unlink()
                continue
            os.replace(pending, path)
            launch(name)
            opened.append(name)
        except (ValueError, OSError, sp.SubprocessError):
            continue
    return opened


GUARD = ['tmux', '-S', str(BASE/'guard.sock'), '-f', '/dev/null']


def guarding():
    return sp.run([*GUARD, 'has-session', '-t', '=sohub-guard'], stdout=sp.DEVNULL, stderr=sp.DEVNULL).returncode == 0


def guard(action):
    """Bring back sessions after a failure, and open again those asked for on the phone. Never approves anything."""
    if action == 'status':
        print('Guard running.' if guarding() else 'Guard stopped.')
    elif action == 'stop':
        if guarding():
            sp.run([*GUARD, 'kill-session', '-t', '=sohub-guard'], check=True)
    elif action == 'start':
        if not guarding():
            sp.run([*GUARD, 'new-session', '-d', '-s', 'sohub-guard', '-c', str(ROOT), sys.executable, '-IB',
                    str(Path(__file__).resolve()), 'guard', '_run'], check=True)
        print('Guard running.')
    elif action == '_run':
        compose, env, _ = runtime(0)
        failing = None
        agents = runpy.run_path(str(Path(__file__).with_name('folder_agents.py')))
        failed_agent = None
        while True:
            for name in profiles():
                try:
                    if recover(name):
                        print(time.strftime('%H:%M:%S'), name, 'resumed', flush=True)
                except (KeyError,TypeError,ValueError, OSError, sp.SubprocessError) as error:
                    print(time.strftime('%H:%M:%S'), name, type(error).__name__, flush=True)
            try:
                asked = sp.run([*compose, 'php', 'scripts/reopen.php'], env=env, stdin=sp.DEVNULL, capture_output=True, text=True, timeout=15)
                if asked.returncode != failing:
                    failing = asked.returncode
                    print(time.strftime('%H:%M:%S'), 'requests unreadable' if failing else 'requests read', flush=True)
                threads = {row for row in asked.stdout.splitlines() if re.fullmatch('[0-9a-f]{64}', row)}
                if threads:
                    print(time.strftime('%H:%M:%S'), 'asked again', *(reopen(threads) or ['none running']), flush=True)
            except (OSError, sp.SubprocessError):
                pass
            try:
                failed_agent = agents['check'](globals(), compose, env, failed_agent)
            except agents['ERRORS']:
                print(time.strftime('%H:%M:%S'), 'agent directory unavailable', flush=True)
            time.sleep(8)
    else:
        raise ValueError('Unknown guard action')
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
                note = ''
                if state(name) == 'registered' and outdated(relay_age(relay(name))):
                    note = 'older than the installed relay code, see reload'
                print(name, state(name), *([note] if note else []), sep='\t')
            except (ValueError, OSError, sp.SubprocessError):
                print(name, 'invalid', sep='\t')
    return 0


def main():
    os.chdir(ROOT)
    os.umask(0o077)
    args = sys.argv[1:]
    if args == ['list']:
        return listing()
    if len(args) == 2 and args[0] == 'guard' and args[1] in ('start', 'stop', 'status', '_run'):
        return guard(args[1])
    if len(args)==2 and args[0]=='follow':
        enable_holder(args[1])
        return 0
    if len(args)==2 and args[0]=='_follow':
        return serve(args[1],following=True)
    if len(args) != 2 or args[0] not in ('start', 'resume', 'stop', 'status', 'watch', '_watch', '_serve', 'check-upgrade', 'upgrade', '_upgrade', 'check-completed', 'upgrade-completed', '_completed', 'reload'):
        sys.exit('Usage: python3 -IB scripts/dev/links.py list|start NAME|resume NAME|status NAME|watch NAME|check-upgrade NAME|upgrade NAME|check-completed NAME|upgrade-completed NAME|reload NAME|stop NAME|guard start|stop|status')
    command, name = args
    if command == 'reload':
        return reload(name)
    if command in ('check-upgrade','upgrade','_upgrade','check-completed','upgrade-completed','_completed'):
        return upgrade(name,command)
    if command == 'watch':
        return schedule(name)
    if command == '_watch':
        return watch(name)
    if command == 'resume':
        return resume(name)
    if command == 'start':
        code = start(name)
        if not guarding():
            guard('start')
        return code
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
