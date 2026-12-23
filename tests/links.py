# @author Florent HAZARD <f.hazard@sowapps.com>
"""Check scoped link profiles with mocks only. No tmux, Docker, network or real client is used."""
import json
import os
import runpy
import socket
import subprocess
import tempfile
import time
import uuid
from pathlib import Path
from unittest.mock import Mock, patch

source = Path(__file__).resolve().parents[1]
links = runpy.run_path(str(source / 'scripts/dev/links.py'))
glob = links['serve'].__globals__
PIN = ('pinned',)
held = []


def mode(path):
    return os.stat(path).st_mode & 0o777


def write(directory, cfg, perm=0o600):
    path = directory / 'config.json'
    path.unlink(missing_ok=True)
    path.write_text(json.dumps(cfg))
    path.chmod(perm)


def fixture(private, name, client='codex', pane='%1'):
    directory = private / 'links' / name
    directory.mkdir(mode=0o700)
    binary = private / client
    if not binary.exists():
        binary.write_text('#!/bin/sh\n')
        binary.chmod(0o755)
    endpoint = socket.socket(socket.AF_UNIX)
    endpoint.bind(str(private / (name + '.s')))
    held.append(endpoint)
    thread = str(uuid.uuid4())
    log = private / (('rollout-2030-' + thread) if client == 'codex' else thread)
    log = log.with_name(log.name + '.jsonl')
    log.write_text('{}\n')
    cfg = dict(client=client, binary=str(binary), socket=str(private / (name + '.s')), pane=pane, log=str(log),
               actor=str(uuid.uuid4()), org=str(uuid.uuid4()), label='Fleet one', until=int(time.time()) + 3600,
               server='forge', project='sohub')
    write(directory, cfg)
    return directory, cfg


def refused(call, message):
    try:
        call()
    except (ValueError, OSError):
        return
    raise AssertionError(message)


def run_serve(name):
    commands = []
    offer, driver = Mock(), Mock()
    driver.poll.return_value = driver.returncode = 0

    def launch(args, **kwargs):
        commands.append((args, kwargs))
        return offer if len(commands) == 1 else driver
    with patch('signal.signal'), patch('subprocess.Popen', launch), patch.dict(glob, identity=Mock(return_value=PIN)):
        assert links['serve'](name) == 0
    return commands, offer


with tempfile.TemporaryDirectory(dir='/tmp') as raw:
    private = Path(raw).resolve() / 'forge'
    private.mkdir(mode=0o700)
    (private / 'links').mkdir(mode=0o700)
    base = private / 'links'
    patch.dict(glob, PRIVATE=private, BASE=base, MAIN=private / 'link.conf').start()
    directory, cfg = fixture(private, 'alpha')
    assert links['load']('alpha') == dict(cfg, bash_child=False)
    print('Valid private profile accepted.')

    # Each tampering is refused.
    soon, late = int(time.time()) - 5, int(time.time()) + 90000
    for key, value in [('actor', 'not-a-uuid'), ('org', str(uuid.uuid4()).upper()), ('pane', '1'), ('pane', '%1;ls'),
                       ('client', 'other'), ('binary', 'codex'), ('binary', '/bin/../bin/sh'), ('socket', str(private)),
                       ('log', '/etc/passwd'), ('label', 'bad\nlabel'), ('label', 'x' * 91), ('server', ''),
                       ('project', 'p' * 65), ('until', soon), ('until', late), ('until', True),
                       ('bash_child', 'yes'), ('extra', 'field')]:
        write(directory, dict(cfg, **{key: value}))
        refused(lambda: links['load']('alpha'), key)
    for perm in (0o644, 0o640, 0o400):
        write(directory, cfg, perm)
        refused(lambda: links['load']('alpha'), 'mode %o' % perm)
    write(directory, cfg)
    refused(lambda: links['load']('Alpha'), 'uppercase name')
    refused(lambda: links['load']('../alpha'), 'path name')
    (directory / 'config.json').rename(private / 'real.json')
    (directory / 'config.json').symlink_to(private / 'real.json')
    refused(lambda: links['load']('alpha'), 'symlinked config')
    (directory / 'config.json').unlink()
    (private / 'real.json').rename(directory / 'config.json')
    with patch('os.getuid', return_value=os.getuid() + 1):
        refused(lambda: links['load']('alpha'), 'foreign owner')
    directory.chmod(0o750)
    refused(lambda: links['load']('alpha'), 'shared directory')
    directory.chmod(0o700)
    links['load']('alpha')
    print('Mode, owner, symlink, field and expiry checks passed.')

    claude, claude_cfg = fixture(private, 'beta', 'claude', '%2')
    assert links['load']('beta')['client'] == 'claude'
    write(claude, dict(claude_cfg, bash_child=True))
    refused(lambda: links['load']('beta'), 'Claude Bash child')
    write(claude, claude_cfg)

    # Command lines, environment and per-client flags.
    os.environ['SECRET_FOR_TEST'] = 'x'
    commands, offer = run_serve('alpha')
    (recipient, options), (link, host) = commands
    assert recipient[:4] == ['docker', 'compose', '--project-name', 'sohub'] and 'scripts/offer.php' in recipient
    assert recipient[-4:-1] == [cfg['actor'], cfg['org'], cfg['label']] and recipient[-1] == link[-1]
    assert host['stdin'] is offer.stdout and options['stdout'] == subprocess.PIPE
    assert link[:2] == ['bash', '-ec'] and link[3:11] == [
        'sohub-link', 'codex', cfg['binary'], cfg['socket'], cfg['pane'], cfg['log'], str(directory / 'ledger'), cfg['label']]
    assert not any(call[1].get('shell') for call in commands)
    env = host['env']
    for flag in ('IMAGES', 'STEERING', 'OUTBOUND', 'SHARING', 'ACTIVITY'):
        assert env['SOHUB_SESSION_' + flag] == '1'
    assert env['SOHUB_SESSION_SERVER'] == 'forge' and env['SOHUB_SESSION_PROJECT'] == 'sohub'
    assert 'SOHUB_CODEX_BASH_CHILD' not in env and 'SECRET_FOR_TEST' not in env
    assert mode(directory / 'ledger') == 0o700 and mode(directory / 'link.log') == 0o600
    write(directory, dict(cfg, bash_child=True))
    assert run_serve('alpha')[0][1][1]['env']['SOHUB_CODEX_BASH_CHILD'] == '1'
    write(directory, cfg)
    commands, _ = run_serve('beta')
    assert 'SOHUB_SESSION_STEERING' not in commands[1][1]['env'] and commands[1][0][4] == 'claude'
    print('Pipe, environment and per-client flags passed.')

    # A replaced client stops both processes.
    offer, driver = Mock(), Mock()
    offer.poll.return_value = driver.poll.return_value = None
    processes = iter([offer, driver])
    with patch('signal.signal'), patch('subprocess.Popen', lambda *a, **k: next(processes)), patch('time.sleep'), \
            patch.dict(glob, identity=Mock(side_effect=[PIN, ('replaced',)])):
        assert links['serve']('alpha') == 1
    driver.terminate.assert_called_once()
    offer.terminate.assert_called_once()
    messages = Mock()
    with patch('time.sleep'), patch.dict(glob, identity=Mock(side_effect=[OSError, subprocess.TimeoutExpired('t', 1), PIN])):
        links['monitor'](cfg, PIN, messages)
    with patch.dict(glob, identity=Mock(return_value=('other',))):
        refused(lambda: links['monitor'](cfg, PIN, messages), 'changed identity')
    print('Automatic stop on client replacement passed.')

    # The same pane or conversation cannot be bound twice.
    twin, twin_cfg = fixture(private, 'gamma')
    write(twin, dict(twin_cfg, socket=cfg['socket'], pane=cfg['pane']))
    states = {'alpha': True}
    with patch.dict(glob, active=lambda name: states.get(name, False)):
        refused(lambda: links['exclusive']('gamma', links['load']('gamma')), 'same pane twice')
        write(twin, dict(twin_cfg, log=cfg['log']))
        refused(lambda: links['exclusive']('gamma', links['load']('gamma')), 'same conversation twice')
        states['alpha'] = False
        links['exclusive']('gamma', links['load']('gamma'))
        links['exclusive']('beta', links['load']('beta'))
    print('Duplicate binding prevention passed.')

    # Only per-profile tmux metadata commands are used.
    calls = []

    def record(args, *a, **k):
        calls.append(list(args))
        return Mock(returncode=1)
    with patch('subprocess.run', record):
        links['stop']('alpha')
        links['listing']()
    assert calls and all(call[0] == 'tmux' for call in calls)
    assert not any(word in call for call in calls for word in ('capture-pane', 'send-keys', 'paste-buffer', 'pipe-pane'))
    assert calls[0][1:3] == ['-S', str(base / 'alpha' / 'ctl.sock')]
    print('Isolated per-profile controller and metadata-only access passed.')

    # State comes from the private log only.
    with patch.dict(glob, active=lambda name: True):
        (directory / 'link.log').write_bytes(b'Waiting for device approval.\n')
        assert links['state']('alpha') == 'waiting for approval'
        (directory / 'link.log').write_bytes(b'Session registered.\n')
        assert links['state']('alpha') == 'registered'
        (directory / 'link.log').chmod(0o644)
        refused(lambda: links['state']('alpha'), 'shared log')
    for endpoint in held:
        endpoint.close()
    print('Scoped link profile checks passed.')
