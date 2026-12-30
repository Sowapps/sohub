# @author Florent HAZARD <f.hazard@sowapps.com>
"""Exercise real local driver replacement only inside the disposable bridge."""
from pathlib import Path
from unittest.mock import patch
import os
import runpy
import signal
import subprocess as sp
import sys
import tempfile
import time


class DriverEvents:
    """One startup for the browser. Each replacement needs its own server verification."""
    def __init__(self):
        self.phase = 'initial'
        self.crashed = 0
        self.announced = False
        self.pending = False

    def replace(self):
        if self.phase != 'ready' or self.pending:
            raise RuntimeError('No verified driver to replace')
        self.pending = True
        self.phase = 'stopping'

    def observe(self, line):
        if line == b'Reconnecting the same session.\n':
            # Both PHP and its controller can report the same restart.
            self.phase = 'reconnecting'
            return 'restart'
        if line == b'Original session verified by server.\n':
            if not self.crashed or self.phase != 'reconnecting':
                raise RuntimeError('Unexpected server verification')
            self.phase = 'verified'
            return 'verified'
        if line == b'Session registered.\n':
            if self.phase == 'initial':
                self.phase = 'stopping'
                self.crashed = 1
                return 'kill'
            if self.phase != 'verified':
                raise RuntimeError('Registration without fresh server verification')
            if self.crashed == 1:
                self.phase = 'stopping'
                self.crashed = 2
                return 'hangup'
            self.phase = 'ready'
            if not self.announced:
                self.announced = True
                return 'forward'
            if self.pending:
                self.pending = False
                return 'replacement'
            return 'extra'
        if line == b'Reply confirmed.\n':
            if self.phase != 'ready':
                raise RuntimeError('Reply without a verified registration')
            return 'forward'
        return 'diagnostic'


def main():
    assert os.environ.get('TEST_RENEWAL') and os.environ.get('TEST_LEDGER') == sys.argv[-3]
    assert sys.argv[1:3] == ['php','-d'] and sys.argv[4]=='scripts/link.php'
    start = runpy.run_path('scripts/dev/driver.py')['supervise']
    deadline = int(time.mktime(time.strptime(sys.argv[-1],'%Y-%m-%dT%H:%M:%SZ'))-time.timezone)
    spawn = sp.Popen
    child = None
    offset = 0
    waiting = Path(os.environ['TEST_LEDGER']).parent/'pending-turn'
    events = DriverEvents()
    restarting = None
    extra_verified = False
    injecting_extra = False

    def launch(*args, **kwargs):
        nonlocal child
        process = spawn(*args, **kwargs)
        if args and args[0][0] == 'php':
            child = process
        return process

    def finish(*_):
        if events.phase != 'ready':
            raise SystemExit('Driver stopped before verified registration, phase '+events.phase)
        raise SystemExit(0)

    signal.signal(signal.SIGTERM,finish)
    with tempfile.TemporaryFile() as output:
        def monitor():
            nonlocal offset, restarting, extra_verified, injecting_extra
            lines = os.pread(output.fileno(),65536,offset).splitlines(keepends=True)
            for line in lines:
                if not line.endswith(b'\n'):
                    break
                offset += len(line)
                event = events.observe(line)
                if event == 'kill':
                    child.kill()
                elif event == 'hangup':
                    child.send_signal(signal.SIGHUP)
                elif event == 'forward':
                    sys.stdout.buffer.write(line)
                    sys.stdout.flush()
                elif event == 'replacement':
                    assert restarting is not None
                    print(f'Full replacement took {time.monotonic()-restarting:.1f}s',file=sys.stderr)
                    restarting = None
                    waiting.unlink()
                    print('Verified replacement during pending answer',file=sys.stderr)
                elif event == 'extra':
                    extra_verified = True
                    injecting_extra = False
                    print('Verified additional driver registration',file=sys.stderr)
                elif event == 'restart':
                    print('Restarting isolated link after child failure',file=sys.stderr)
                elif event == 'diagnostic':
                    print('Bridge driver diagnostic',file=sys.stderr)
            # Drain buffered registration events before arming the pending-turn barrier.
            # Only a later verified replacement may release the model.
            if events.phase == 'ready' and not injecting_extra and waiting.exists():
                sql = "SELECT count(*) FROM delivery WHERE state='transmitted'"
                if (int(sp.check_output(['psql','-XAtc',sql],text=True))
                        and child.poll() is None and offset == os.fstat(output.fileno()).st_size):
                    # Reproduce the extra transport restart seen during the
                    # Codex burst even if this run never reached the rate limit.
                    # Its registration must not release the pending model turn.
                    if (not extra_verified and os.environ.get('TEST_NAME') == 'codex'
                            and waiting.with_name('held').exists()):
                        injecting_extra = True
                        child.kill()
                        return
                    events.replace()
                    restarting = time.monotonic()
                    child.terminate()

        with patch('subprocess.Popen',launch), tempfile.TemporaryDirectory() as volatile:
            status = start([],os.environ,sys.argv[1:],os.environ,output,monitor,lambda:None,
                           deadline,sys.stdin.buffer.readline(256),folder=Path(volatile))
            if not status and events.phase != 'ready':
                sys.exit('A technical signal closed the authorized session')
            sys.exit(status)


if __name__ == '__main__':
    main()
