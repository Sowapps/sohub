# @author Florent HAZARD <f.hazard@sowapps.com>
"""Two isolated process owners driven by tests/access/folder-lifecycle.php. No terminal or forge."""
from contextlib import ExitStack
import hashlib
import json
import os
from pathlib import Path
import runpy
import subprocess as sp
import sys
import tempfile
import uuid

source = Path(__file__).resolve().parents[1]
links = runpy.run_path(str(source/'scripts/dev/links.py'))
agents = runpy.run_path(str(source/'scripts/dev/folder_agents.py'))


class ProcessHost:
    """Only this serial controller owns the child. No PID supplied by another party."""
    def __init__(self, script, run=None, thread=None):
        self.script = script
        self.run = run
        self.thread = thread
        self.child = None
        self.online = True
        self.starts = self.stops = 0
        if run:
            self.start()

    def start(self):
        self.child = sp.Popen(['/bin/bash', str(self.script)], cwd=self.script.parents[2], env={},
                              start_new_session=True, stdin=sp.DEVNULL, stdout=sp.DEVNULL, stderr=sp.DEVNULL)
        self.starts += 1

    def close(self):
        if self.child and self.child.poll() is None:
            self.child.terminate()
            self.child.wait(timeout=5)
            self.stops += 1

    def observe(self):
        if not self.online:
            raise OSError('Offline')
        if self.child and self.child.poll() is None:
            return 'running', self.run, self.thread
        return 'stopped', self.run, None

    def apply(self, action, expected_run):
        state, run, thread = self.observe()
        if run != expected_run or thread:
            raise ValueError('Different process')
        if action == 'stop' and state == 'running':
            self.close()
        elif state == 'stopped' and action == ('restart' if run else 'background'):
            self.run = str(uuid.uuid4())
            self.start()
        else:
            raise ValueError('Unsupported transition')

    def report(self):
        return [self.starts, self.stops, self.child.pid if self.child and self.child.poll() is None else None]


def exercise():
    if not os.environ.get('SOHUB_TEST_DSN') or os.environ['SOHUB_TEST_DSN'] != os.environ.get('SOHUB_DSN'):
        raise ValueError('Test database required')
    config = json.loads(input())
    with ExitStack() as cleanup:
        folder = Path(cleanup.enter_context(tempfile.TemporaryDirectory()))
        private = folder/'hub/local/forge'
        private.mkdir(parents=True, mode=0o700)
        links.update(ROOT=folder/'hub', PRIVATE=private)
        path = private/'agents.json'
        specs, hosts = [], []
        for root, server, project, mode in [('studio', 'Atlas', 'Studio', 'foreground'),
                                             ('garden', 'South', 'Garden', 'background')]:
            script = folder/root/'scripts/dev/sample.sh'
            script.parent.mkdir(parents=True)
            script.write_text('exec /bin/sleep 120\n')
            specs.append(dict(root=root, server=server, project=project, label='Sample', code='SAMPLE', mode=mode,
                              actor=config['actor'], org=config['org'], source=config['source'],
                              sha256=hashlib.sha256(script.read_bytes()).hexdigest()))
            host = ProcessHost(script, config['run'], config['thread']) if mode == 'foreground' else ProcessHost(script)
            cleanup.callback(host.close)
            hosts.append(host)
        path.write_text(json.dumps(specs))
        path.chmod(0o600)
        adapters = dict(zip(agents['declarations'](links, path), hosts, strict=True))
        failed = None
        for command in sys.stdin:
            if command == 'offline\n':
                hosts[1].online = False
            elif command == 'online\n':
                hosts[1].online = True
            elif command != 'check\n':
                raise ValueError('Unknown fixture step')
            failed = agents['check'](links, [], os.environ, failed, adapters)
            if failed:
                raise RuntimeError('Unexpected fixture failure')
            print(json.dumps([host.report() for host in hosts]), flush=True)


if __name__ == '__main__':
    exercise()
