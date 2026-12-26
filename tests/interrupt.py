# @author Florent HAZARD <f.hazard@sowapps.com>
"""Stop a terminal run midway and check that its private tmux leaves nothing behind. No real client or model."""
import os
from pathlib import Path
import signal
import subprocess as sp
import sys
import tempfile
import time

ROOT = Path(__file__).resolve().parents[1]


def wait(check, label):
    deadline = time.monotonic() + 10
    while time.monotonic() < deadline:
        if check():
            return
        time.sleep(.05)
    raise AssertionError(label)


def running(pid):
    try:
        return Path('/proc', str(pid), 'stat').read_text().rpartition(')')[2].split()[0] != 'Z'
    except (FileNotFoundError, ProcessLookupError):
        return False


def interrupted(number):
    # A short path: the tmux socket must fit the kernel limit.
    with tempfile.TemporaryDirectory(prefix='sohub-stop-', dir='/tmp') as name:
        base = Path(name)
        record = base/'pid'
        # Stands for the client: it records its process and never becomes ready.
        client = base/'claude'
        client.write_text(f'#!/bin/sh\necho $$ > "{base}/pid.tmp"\nmv "{base}/pid.tmp" "{record}"\nexec sleep 60\n')
        client.chmod(0o700)
        env = dict(os.environ, PATH=name+':'+os.environ['PATH'], TMPDIR=name)
        run = sp.Popen([sys.executable, '-IB', 'tests/terminal.py', 'claude'], cwd=ROOT, env=env)
        try:
            wait(record.exists, 'The stand-in client did not start')
            pid = int(record.read_text())
            run.send_signal(number)
            assert run.wait(timeout=20) == 128+number, run.returncode
            wait(lambda: not running(pid), 'The client survived the interrupted run')
            assert not list(base.glob('sohub-test-*')), 'The private directory remains'
        finally:
            if run.poll() is None:
                run.kill()
                run.wait()
            # After a failure, stop only the servers on sockets below our own directory.
            for socket in base.glob('sohub-test-*/socket'):
                sp.run(['tmux', '-S', str(socket), 'kill-server'], capture_output=True, timeout=5)


if __name__ == '__main__':
    for number in (signal.SIGTERM, signal.SIGHUP, signal.SIGINT):
        # An ignored signal is inherited by the run, which rightly leaves it ignored.
        if signal.getsignal(number) != signal.SIG_IGN:
            interrupted(number)
            print('PASS', number.name, 'left no client or private directory', flush=True)
