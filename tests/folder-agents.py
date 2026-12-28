# @author Florent HAZARD <f.hazard@sowapps.com>
"""Exercise real project wrappers with an isolated stand-in for forge. No system launcher or service."""
import contextlib
import hashlib
import json
import os
from pathlib import Path
import runpy
import socket
import subprocess as sp
import tempfile
import uuid
from unittest.mock import patch

source = Path(__file__).resolve().parents[1]
links = runpy.run_path(str(source/'scripts/dev/links.py'))
agents = runpy.run_path(str(source/'scripts/dev/folder_agents.py'))
check = agents['check']
real_run = sp.run


def isolated_run(command, **kwargs):
    if command[0] == '/bin/bash':
        assert command == ['/bin/bash', str(script)]
        assert kwargs['stdin'] == sp.DEVNULL and kwargs['cwd'] == root
        # The isolated launcher is the only name visible to the wrapper.
        kwargs['env'] = {'PATH': str(bin_dir)}
    else:
        assert command == ['forge', 'agent', 'where', 'ADP']
        kwargs['env'] = {'PATH': str(bin_dir)}
    return real_run(command, **kwargs)


def refused(action):
    try:
        action()
    except agents['ERRORS']:
        return
    raise AssertionError('Expected refusal')


with tempfile.TemporaryDirectory() as work, socket.socket(socket.AF_UNIX) as endpoint:
    folder = Path(work)
    root = folder/'studio'
    private = folder/'hub/local/forge'
    private.mkdir(parents=True, mode=0o700)
    links.update(ROOT=folder/'hub', PRIVATE=private)
    script = root/'scripts/dev/adp.sh'
    script.parent.mkdir(parents=True)
    script.write_text('exec forge agent start ADP -- project-command\n')
    spec = dict(root='studio', code='ADP', server='Lab', project='Studio', label='Studio Codex',
                sha256=hashlib.sha256(script.read_bytes()).hexdigest(),
                actor=str(uuid.uuid4()), org=str(uuid.uuid4()), source=str(uuid.uuid4()))
    path = private/'agents.json'

    def save(*entries):
        path.write_text(json.dumps(entries))
        path.chmod(0o600)

    bin_dir = folder/'bin'
    bin_dir.mkdir()
    fake = bin_dir/'forge'
    endpoint.bind(str(folder/'mux'))
    fake.write_text(f'''#!/bin/sh
set -eu
case "$*" in
    "agent where ADP")
        [ ! -e broken ] || exit 2
        [ -e session ] || exit 1
        printf 'session=studio/ADP\\nsocket={folder}/mux\\npane=%%1\\npid={os.getpid()}\\n' ;;
    "agent start ADP -- project-command")
        [ ! -e fail ] || exit 1
        [ -e session ] && echo join >> calls || echo start >> calls
        : > session ;;
    *) exit 2 ;;
esac
''')
    fake.chmod(0o700)
    assert check(links, [], {}, None) is None
    save(spec)
    key, = agents['declarations'](links, path)
    calls = root/'calls'
    sent = []

    def step(request='', callback=None, failed=None, hosts=None):
        def exchange(compose, env, inventory):
            sent.append(inventory)
            if callback:
                callback()
            return request
        with patch.dict(check.__globals__, exchange=exchange):
            return check(links, [], {}, failed, hosts)

    with contextlib.chdir(root), patch.object(sp, 'run', isolated_run):
        step()
        row = sent[-1][key]
        assert row['state'] == 'stopped' and set(row) == {'owner', 'label', 'project', 'server', 'state'}
        assert row['owner'] == hashlib.sha256('/'.join(spec[k] for k in ('actor','org','source')).encode()).hexdigest()
        refused(lambda: step('1'*64))
        refused(lambda: step(key, lambda: save(dict(spec, root='another'))))
        # A missing managed profile must not disable the stopped agent in a different folder.
        bad = dict(spec, root='garden', project='Garden', label='Garden Codex', profile='missing')
        save(bad, spec)
        other = next(k for k in agents['declarations'](links, path) if k != key)
        refused(lambda: step(other))
        assert sent[-1][other]['state'] == 'unavailable' and sent[-1][key]['state'] == 'stopped'
        assert not calls.exists()
        assert step(key) is None
        # A duplicate claim arriving after the start must not reach the wrapper even with no verified thread.
        refused(lambda: step(key))
        assert sent[-1][key]['state'] == 'running' and 'thread' not in sent[-1][key]
        assert calls.read_text().splitlines() == ['start']
        save(spec)
        # A profile with a shell leader must match the foreground client, not the shell.
        profile = dict(socket=str(folder/'mux'), pane='%1')
        entry = (dict(spec, profile='studio'), root, profile, 'thread', row)
        with patch.dict(links, active=lambda name: True,
                        identity=lambda cfg: ('server', 'id', '%1', 'shell', 'start', str(os.getpid()))):
            assert agents['observe'](links, entry)['thread'] == 'thread'
            profile['pane'] = '%2'
            assert 'thread' not in agents['observe'](links, entry)
        # Neither direction of a terminal state change during a claim may invoke the launcher.
        refused(lambda: step(key, lambda: (root/'session').unlink()))
        refused(lambda: step(key, lambda: (root/'session').touch()))
        (root/'session').unlink()
        (root/'broken').touch()
        refused(lambda: step(key))
        assert sent[-1][key]['state'] == 'unavailable'
        (root/'broken').unlink()
        (root/'fail').touch()
        assert step(key) == key
        refused(lambda: step(key, failed=key))
        assert sent[-1][key]['state'] == 'failed'
        assert step(failed=key) is None
        step()
        assert sent[-1][key]['state'] == 'stopped'
        for change in (dict(command='ignored'), dict(code='ADP/other'), dict(root='../studio'), dict(actor='invalid')):
            save(dict(spec, **change))
            refused(lambda: step(key))
        save(spec, spec)
        refused(lambda: step(key))
        save(spec)
        # A lifecycle declaration never falls back to launching a project wrapper.
        save(dict(spec, mode='background'))
        worker, = agents['declarations'](links, path)
        step()
        assert sent[-1][worker]['state'] == 'unavailable'
        refused(lambda: step(worker))

        class SimulatedHost:
            run = None
            state = 'stopped'
            effects = []

            def observe(self):
                return self.state, self.run, None

            def apply(self, action, expected_run):
                assert self.run == expected_run
                self.effects.append(action)
                self.state = 'stopped' if action == 'stop' else 'running'
                if self.state == 'running':
                    self.run = str(uuid.uuid4())

        host = SimulatedHost()
        adapters = {worker: host}
        def claim(action, callback=None):
            return step(worker + ' ' + action, callback, hosts=adapters)

        refused(lambda: claim('stop'))
        refused(lambda: claim('background arbitrary'))
        assert claim('background') is None
        previous = host.run
        refused(lambda: claim('background'))
        refused(lambda: claim('stop ' + previous, lambda: setattr(host, 'run', str(uuid.uuid4()))))
        refused(lambda: claim('stop ' + previous))
        current = host.run
        assert claim('stop ' + current) is None
        refused(lambda: claim('stop ' + current))
        refused(lambda: claim('restart ' + previous))
        assert claim('restart ' + current) is None and host.run != current
        refused(lambda: claim('restart ' + current))
        refused(lambda: claim('stop ' + current))
        assert host.effects == ['background', 'stop', 'restart']
        assert calls.read_text().splitlines() == ['start']
        save(spec)
        path.chmod(0o644)
        refused(lambda: step(key))
        save(spec)
        refused(lambda: step(key, lambda: script.write_text('exit 0\n')))
        assert calls.read_text().splitlines() == ['start']
print('One start, isolated bad profile, lifecycle substitution and refusal on stale or changed runs passed.')
