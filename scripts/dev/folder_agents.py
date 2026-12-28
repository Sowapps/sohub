# @author Florent HAZARD <f.hazard@sowapps.com>
"""Optional private declarations for the common project launcher. No phone-supplied command or path."""
import fcntl
import hashlib
import json
import os
from pathlib import Path
import re
import stat
import subprocess as sp
import time
from typing import Protocol

FIELDS = {'root', 'code', 'sha256', 'label', 'server', 'project', 'actor', 'org', 'source'}
ERRORS = (ValueError, KeyError, TypeError, OSError, sp.SubprocessError)


class AgentHost(Protocol):
    """One local declaration. Compare and act on the same run under the host's own lock."""
    def observe(self) -> tuple[str, str | None, str | None]:
        """Return state, current or last run UUID, and foreground thread digest."""
        ...

    def apply(self, action: str, expected_run: str | None) -> None:
        """Start once, stop only this run, or replace it once after confirmed exit."""
        ...


def digest(value):
    return hashlib.sha256(value.encode()).hexdigest()


def script_for(root, code, expected):
    script = root/'scripts'/'dev'/(code.lower()+'.sh')
    if script.resolve() != script:
        raise ValueError('Project launcher must be local')
    for path in (root, script.parent.parent, script.parent, script):
        info = path.lstat()
        kind = stat.S_ISREG if path == script else stat.S_ISDIR
        if not kind(info.st_mode) or info.st_uid != os.getuid() or info.st_mode & 0o022:
            raise ValueError('Untrusted launcher')
    if script.stat().st_size > 32768 or hashlib.sha256(script.read_bytes()).hexdigest() != expected:
        raise ValueError('Launcher changed')
    return script


def managed_profile(links, spec, root, code):
    directory = links['profile_dir'](spec['profile'])
    links['owned'](directory/'launcher.json', stat.S_ISREG, 0o600)
    cfg = links['load'](spec['profile'], expiry=False, retired=True)
    if (json.loads((directory/'launcher.json').read_bytes()) != {'root': str(root), 'code': code}
            or any(cfg[k] != spec[k] for k in ('actor', 'org', 'server', 'project', 'label'))):
        raise ValueError('Different managed profile')
    return cfg, links['thread_key'](cfg)


def declarations(links, path):
    links['owned'](links['PRIVATE'], stat.S_ISDIR)
    if links['owned'](path, stat.S_ISREG, 0o600).st_size > 65536:
        raise ValueError('Inventory too large')
    specs = json.loads(path.read_bytes())
    if not isinstance(specs, list) or len(specs) > 32:
        raise ValueError('Invalid declarations')
    terminals, names, projects, result = set(), set(), {}, {}
    for spec in specs:
        if (not isinstance(spec, dict) or set(spec) not in (FIELDS, FIELDS | {'profile'}, FIELDS | {'mode'})
                or ('mode' in spec and spec['mode'] not in ('foreground', 'background'))
                or not all(isinstance(spec[field], str) for field in FIELDS)
                or not links['NAME'].fullmatch(spec['root']) or not re.fullmatch('[A-Z0-9_-]{1,20}', spec['code'])
                or not re.fullmatch('[0-9a-f]{64}', spec['sha256'])):
            raise ValueError('Invalid declaration')
        root, code = links['ROOT'].parent/spec['root'], spec['code']
        labels = {field: links['label_of'](spec[field], 90 if field == 'label' else 64)
                  for field in ('server', 'project', 'label')}
        name = tuple(labels.values())
        if (any('/' in v or '\\' in v for v in name) or (root, code) in terminals or name in names
                or projects.setdefault(name[:2], root) != root):
            raise ValueError('Ambiguous declaration')
        terminals.add((root, code))
        names.add(name)
        owner = digest('/'.join(links['uuid_of'](spec[field]) for field in ('actor', 'org', 'source')))
        if 'mode' in spec:
            labels['mode'] = spec['mode']
        cfg = thread = None
        if 'profile' in spec:
            try:
                cfg, thread = managed_profile(links, spec, root, code)
            except ERRORS:
                # Preserve the declaration for its owner. A broken profile never becomes terminal-only.
                pass
        key = digest(json.dumps([spec, thread], sort_keys=True))
        result[key] = (spec, root, cfg, thread, dict(labels, owner=owner))
    return result


def observe(links, entry, host: AgentHost | None = None):
    spec, root, cfg, thread, row = entry
    if 'profile' in spec and cfg is None:
        raise ValueError('Managed profile unavailable')
    script_for(root, spec['code'], spec['sha256'])
    if 'mode' in spec:
        if host is None:
            raise ValueError('No lifecycle adapter')
        state, run, thread = host.observe()
        if state not in ('running', 'stopped') or (state == 'running' and not run):
            raise ValueError('Unknown run')
        seen = dict(row, state=state)
        if run is not None:
            seen['run'] = links['uuid_of'](run)
        if spec['mode'] == 'foreground' and state == 'running':
            if not isinstance(thread, str) or not re.fullmatch('[a-f0-9]{64}', thread):
                raise ValueError('Unknown thread')
            seen['thread'] = thread
        elif thread is not None:
            raise ValueError('Unexpected thread')
        return seen
    try:
        socket, pane, pid = links['locate'](root, spec['code'])
    except sp.CalledProcessError as error:
        # Only the documented absence code can qualify. A legacy or ambiguous terminal blocks a start.
        if error.returncode != 1 or (cfg and links['active'](spec['profile'])):
            raise ValueError('Unverified absence') from error
        return dict(row, state='stopped')
    seen = dict(row, state='running')
    if cfg and socket == cfg['socket'] and pane == cfg['pane'] and links['active'](spec['profile']):
        if links['identity'](cfg)[5] == pid:
            seen['thread'] = thread
    return seen


def exchange(compose, env, inventory):
    reply = sp.run([*compose, 'php', 'scripts/agents.php'], input=json.dumps(inventory), env=env,
                   text=True, capture_output=True, timeout=10, check=True)
    return reply.stdout.strip()


def check(links, compose, env, failed, hosts: dict[str, AgentHost] | None = None):
    path = links['PRIVATE']/'agents.json'
    if not os.path.lexists(path):
        return None
    links['owned'](links['PRIVATE'], stat.S_ISDIR)
    fd = os.open(path.with_suffix('.lock'), os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
    with os.fdopen(fd, 'r+') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        current = declarations(links, path)
        hosts = hosts or {}
        inventory, observations = {}, {}
        for key, entry in current.items():
            try:
                observations[key] = observe(links, entry, hosts.get(key))
                item = dict(observations[key])
                if key == failed and item['state'] == 'stopped':
                    item['state'] = 'failed'
                inventory[key] = item
            except ERRORS:
                inventory[key] = dict(entry[-1], state='unavailable')
        started = time.monotonic()
        claim = exchange(compose, env, inventory)
        if not claim:
            # Report a failed attempt for one pass. Retry requires another stopped observation and a new press.
            return None
        key, separator, instruction = claim.partition(' ')
        row = inventory[key]
        if 'mode' in row:
            expected = {('running', True): 'stop', ('stopped', False): 'background',
                        ('stopped', True): 'restart'}.get((row['state'], 'run' in row))
            action = instruction.partition(' ')[0]
            if (row['mode'] != 'background' or action != expected
                    or instruction != action + (' ' + row['run'] if 'run' in row else '')):
                raise ValueError('Invalid lifecycle claim')
        elif separator or row['state'] != 'stopped':
            raise ValueError('No verified stopped agent')
        # Re-read the pinned selection after the claim. Never invoke a wrapper for a running terminal.
        entry = declarations(links, path)[key]
        if observe(links, entry, hosts.get(key)) != observations[key] or time.monotonic() - started > 15:
            raise ValueError('Agent changed')
        if 'mode' in row:
            host = hosts[key]
            try:
                host.apply(action, row.get('run'))
                after = observe(links, entry, host)
                if action == 'stop':
                    if after['state'] != 'stopped' or after.get('run') != row['run']:
                        raise ValueError('Stop unconfirmed')
                elif after['state'] != 'running' or after['run'] == row.get('run'):
                    raise ValueError('New run unconfirmed')
                return None
            except ERRORS:
                return key
        spec, root = entry[:2]
        script = script_for(root, spec['code'], spec['sha256'])
        try:
            # The reviewed project wrapper invokes forge agent start in its project. No arguments or terminal.
            sp.run(['/bin/bash', str(script)], cwd=root, stdin=sp.DEVNULL, stdout=sp.DEVNULL, stderr=sp.DEVNULL,
                   env={'HOME': str(Path.home()), 'PATH': '/usr/local/bin:/usr/bin:/bin'}, check=True, timeout=15)
            links['locate'](root, spec['code'])
            return None
        except ERRORS:
            return key
