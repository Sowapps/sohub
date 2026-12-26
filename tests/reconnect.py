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

assert os.environ.get('TEST_RENEWAL') and os.environ.get('TEST_LEDGER') == sys.argv[-3]
assert sys.argv[1:3] == ['php','-d'] and sys.argv[4]=='scripts/link.php'
start=runpy.run_path('scripts/dev/driver.py')['supervise']
deadline=int(time.mktime(time.strptime(sys.argv[-1],'%Y-%m-%dT%H:%M:%SZ'))-time.timezone)
spawn=sp.Popen
child=None
crashed=0
verified=False
offset=0
waiting=Path(os.environ['TEST_LEDGER']).parent/'pending-turn'
recovering=None
def launch(*args,**kwargs):
    global child
    process=spawn(*args,**kwargs)
    if args and args[0][0]=="php": child=process
    return process
def finish(*_):
    raise SystemExit(0)

signal.signal(signal.SIGTERM,finish)
with tempfile.TemporaryFile() as output:
    def monitor():
        global crashed,offset,verified,recovering
        if verified and not recovering and waiting.exists():
            sql="SELECT count(*) FROM delivery WHERE state='transmitted'"
            if int(sp.check_output(['psql','-XAtc',sql],text=True)):
                recovering=waiting
                verified=False
                child.terminate()
        lines=os.pread(output.fileno(),65536,offset).splitlines(keepends=True)
        for line in lines:
            if not line.endswith(b'\n'): break
            offset+=len(line)
            if line==b'Session registered.\n' and crashed < 2:
                if crashed == 0:
                    child.kill()
                else:
                    assert verified
                    verified=False
                    child.send_signal(signal.SIGHUP)
                crashed+=1
            elif line==b'Original session verified by server.\n':
                assert crashed
                verified=True
            elif line in (b'Session registered.\n',b'Reply confirmed.\n'):
                assert verified
                if recovering and line==b'Session registered.\n':
                    recovering.unlink()
                    print('Verified replacement during pending answer',file=sys.stderr)
                    recovering=None
                    continue
                sys.stdout.buffer.write(line)
                sys.stdout.flush()
            elif line==b'Reconnecting the same session.\n':
                print('Restarting isolated link after child failure',file=sys.stderr)
            else:
                print('Bridge driver status',line[:90],file=sys.stderr)
    with patch('subprocess.Popen',launch):
        with tempfile.TemporaryDirectory() as volatile:
            status=start([],os.environ,sys.argv[1:],os.environ,output,monitor,lambda:None,
                         deadline,sys.stdin.buffer.readline(256),folder=Path(volatile))
            if not status and not verified:
                sys.exit('A technical signal closed the authorized session')
            sys.exit(status)
