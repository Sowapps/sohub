# @author Florent HAZARD <f.hazard@sowapps.com>
"""Exercise real child pipes, EOF and resumption without credentials, terminals or containers."""
from pathlib import Path
from unittest.mock import Mock, patch
import os
import runpy
import sys
import tempfile
import time

driver = runpy.run_path(str(Path(__file__).resolve().parents[1]/'scripts/dev/driver.py'))
start = driver['supervise']
with tempfile.TemporaryDirectory() as work, tempfile.TemporaryFile() as output:
    marker = Path(work)/'calls'
    recipient = [sys.executable,'-IB','-c',"""
import sys
from pathlib import Path
path=Path(sys.argv[1])
with path.open('a') as log: print('offer',file=log)
if len(path.read_text().splitlines())<2: sys.exit(1)
print('fixture')
""",str(marker)]
    link = [sys.executable,'-IB','-c',"""
import sys
line=sys.stdin.readline()
sys.exit(75 if line=='' else 0 if line=='fixture\\n' else 1)
"""]
    real_sleep = time.sleep
    def exercise(verify, deadline=600, receiver=recipient, consumer=link, package=None):
        with patch('time.sleep',lambda seconds:real_sleep(.015)):
            return start(receiver,os.environ,consumer,os.environ,output,lambda:None,
                         verify,time.time()+deadline,package)
    verify = Mock()
    assert exercise(verify)==0
    assert marker.read_text().splitlines()==['offer','offer']
    verify.assert_called_once()
    marker.unlink()
    try:
        exercise(Mock(side_effect=ValueError('client replaced')))
    except ValueError:
        pass
    else:
        raise AssertionError('Changed target reopened')
    assert marker.read_text().splitlines()==['offer']
    marker.unlink()
    stop = Mock(side_effect=AssertionError('Unexpected recovery'))
    assert exercise(stop,deadline=60)==1
    assert exercise(stop,consumer=[sys.executable,'-IB','-c','import sys; sys.stdin.read(); sys.exit(1)'])==1
    assert exercise(stop,receiver=[sys.executable,'-IB','-c','pass'])==1
    assert exercise(stop,package=b'fixture\n')==0
    print('Interrupted offer retried once. Replacement, expiry, ambiguous exit and prior registration refused.')

# A live controller may only resume its own complete, current child frame.
import json
import socket
import uuid

with tempfile.TemporaryDirectory() as work, tempfile.TemporaryFile() as output:
    root = Path(work)
    deadline = int(time.time()) + 600
    frame = dict(contact=str(uuid.uuid4()), instance=str(uuid.uuid4()), recipient=str(uuid.uuid4()),
                 host='sh_'+'0'*64, session='sh_'+'1'*64, resume_thread='a'*64,
                 socket=None, deadline=time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime(deadline)))
    raw = json.dumps(frame).encode()+b'\n'
    check = driver['checkpoint']
    assert not check(raw[:-1], root, deadline)
    assert not check(raw+raw, root, deadline)
    assert not check(raw, root, deadline-1)
    assert not check(raw.replace(b'aaaa',b'xxxx'), root, deadline)
    assert not check(raw.replace(b'sh_',b'bad'), root, deadline)
    path = root/(frame['contact']+'.sock')
    with socket.socket(socket.AF_UNIX) as replacement:
        replacement.bind(str(path))
        changed = json.dumps(dict(frame,socket=[1,1])).encode()+b'\n'
        assert not check(changed, root, deadline) and path.is_socket()
        assert not check(raw, root, deadline) and path.is_socket()
        stamp = path.stat()
        valid = json.dumps(dict(frame,socket=[stamp.st_dev,stamp.st_ino])).encode()+b'\n'
        assert check(valid, root, deadline) and not path.exists()
    # Simulate multiple successive crashes, followed by a clean stop. Only the
    # replacement's private stdin receives the binding. No second offer.
    program = """import json,os,sys
from pathlib import Path
path=Path(sys.argv[1])/'calls'
data=sys.stdin.buffer.readline()
if not path.exists(): assert data == b'fixture\\n'
else:
 assert os.environ['SOHUB_DRIVER_HANDOVER']=='1'
 assert json.loads(data)['instance']==sys.argv[2]
with path.open('a') as f: print('run',file=f)
if len(path.read_text().splitlines())==2: os.kill(os.getpid(),9)
if len(path.read_text().splitlines())==3: sys.exit(0)
os.write(int(os.environ['SOHUB_RECOVERY_FD']),"""+repr(valid)+""")
sys.exit(76)
"""
    command=[sys.executable,'-IB','-c',program,str(root),frame['instance'],'until']
    def simulate(recheck):
        with patch('time.sleep',lambda seconds:real_sleep(.015)):
            return start([],os.environ,command,os.environ,output,lambda:None,
                         recheck,deadline,b'fixture\n')
    assert simulate(lambda:None)==0
    assert (root/'calls').read_text().splitlines()==['run']*3
    output.seek(0)
    assert b'sh_' not in output.read()
    (root/'calls').unlink()
    try:
        simulate(Mock(side_effect=ValueError('client replaced')))
    except ValueError:
        pass
    else:
        raise AssertionError('Changed target resumed')
    assert (root/'calls').read_text().splitlines()==['run']
    print('Repeated recovery, private state, expiry, socket replacement and client replacement passed.')

    # Real pipes and child. An updated deadline survives child replacement.
    packet = root/'packet'
    settings = root/'link.conf'
    settings.write_text('client\n'+str(deadline)+'\n')
    program = """import json,os,sys,socket,time
from pathlib import Path
path=Path(sys.argv[1])
data=sys.stdin.buffer.readline()
if data!=b'fixture\\n':
 assert json.loads(data)['deadline']==sys.argv[3] and sys.argv[3]!='until'
 sys.exit(0)
frame=json.loads(sys.argv[2])
sock=socket.socket(socket.AF_UNIX)
file=path/(frame['contact']+'.sock')
sock.bind(str(file))
stat=file.stat()
frame['socket']=[stat.st_dev,stat.st_ino]
os.write(int(os.environ['SOHUB_RECOVERY_FD']),json.dumps(frame).encode()+b'\\n')
import select
fd=int(os.environ['SOHUB_LEASE_FD'])
assert select.select([fd],[],[],3)[0]
(path/'packet').write_bytes(os.read(fd,64))
sys.exit(76)
"""
    command=[sys.executable,'-IB','-c',program,str(root),json.dumps(frame),'until']
    def renew(previous,pin):
        assert json.loads(pin)['instance']==frame['instance']
        with patch('subprocess.run',return_value=sp_result) as run:
            value=driver['renew_lease'](['compose'],{},settings,lambda:None,previous,pin)
            assert pin==run.call_args.kwargs['input'] and not any('sh_' in a for a in run.call_args.args[0])
            return value
    sp_result=Mock(returncode=0,stdout=f'{deadline+28800}\n'.encode())
    with patch('time.sleep',lambda seconds:real_sleep(.015)):
        assert start([],os.environ,command,os.environ,output,lambda:None,lambda:None,
                     deadline,b'fixture\n',renew=renew)==0
    assert int(packet.read_text())==deadline+28800
    assert settings.read_text()==f'client\n{deadline+28800}\n'
    assert settings.stat().st_mode & 0o077==0
    # Two distinct deadlines through the same pipe. Accelerate the supervisor
    # retry clock, leaving the child and its file descriptors untouched.
    settings.write_text(f'client\n{deadline}\n')
    repeat = program.replace('sys.exit(76)', '''assert select.select([fd],[],[],3)[0]
(path/'second').write_bytes(os.read(fd,64))
sys.exit(76)''')
    repeated=[sys.executable,'-IB','-c',repeat,str(root),json.dumps(frame),'until']
    before=[]
    def again(previous,pin):
        before.append(previous)
        assert json.loads(pin)['deadline']==time.strftime('%Y-%m-%dT%H:%M:%SZ',time.gmtime(previous))
        sp_result.stdout=f'{previous+28800}\n'.encode()
        return renew(previous,pin)
    current=time.time()
    with patch('time.time',lambda:current+61*len(before)), patch('time.sleep',lambda seconds:real_sleep(.015)):
        assert start([],os.environ,repeated,os.environ,output,lambda:None,lambda:None,
                     deadline,b'fixture\n',renew=again)==0
    assert before==[deadline,deadline+28800]
    assert int(packet.read_text())==deadline+28800 and int((root/'second').read_text())==deadline+57600
    assert settings.read_text()==f'client\n{deadline+57600}\n'
    sp_result.stdout=f'{deadline+28800}\n'.encode()
    print('Two consecutive private renewals without a new offer passed.')
    # Exit after registration while the lease request is still in flight.
    settings.write_text(f'client\n{deadline}\n')
    closing=program[:program.index('import select')]+"""
os.close(int(os.environ['SOHUB_LEASE_FD']))
time.sleep(.4)
sys.exit(76)
"""
    command=[sys.executable,'-IB','-c',closing,str(root),json.dumps(frame),'until']
    with patch('time.sleep',lambda seconds:real_sleep(.015)):
        assert start([],os.environ,command,os.environ,output,lambda:None,lambda:None,
                     deadline,b'fixture\n',renew=renew)==0
    assert settings.read_text()==f'client\n{deadline+28800}\n'
    sp_result.returncode=1
    assert renew(deadline+28800,raw) is None
    assert settings.read_text()==f'client\n{deadline+28800}\n'
    print('Private lease channel, durable renewal, refused extension and child replacement passed.')

    # Preserve the same anonymous buffer only during verified live replacement.
    live=json.dumps(dict(frame,socket=None)).encode()+b'\n'
    fixture=[sys.executable,'-IB','-c',
        "import os; assert os.pread(int(os.environ['SOHUB_TURNS_FD']),4,0)==b'turn'"]
    with os.fdopen(os.memfd_create('sohub-turns'),'r+b') as turns:
        os.write(turns.fileno(),b'turn')
        verify=Mock()
        assert start([],os.environ,fixture,os.environ,output,lambda:None,verify,deadline,
                     live,resume_turns=turns.fileno())==0
        verify.assert_called_once()
        for packet,fd in [(None,turns.fileno()),(live,output.fileno())]:
            try:
                start([],os.environ,fixture,os.environ,output,lambda:None,verify,deadline,packet,resume_turns=fd)
            except ValueError:
                continue
            raise AssertionError('Unbound turn state accepted')
    print('Live controller handover, named file and fresh offer refusal passed.')

# A killed supervisor leaves a resumable pairing in memory. One that ends by itself leaves nothing.
import signal
import subprocess
with tempfile.TemporaryDirectory(prefix='sh-') as work, tempfile.TemporaryFile() as output:
    root = Path(work)
    folder, ledger = root/'kept', root/'ledger'
    folder.mkdir(mode=0o700)
    ledger.mkdir(mode=0o700)
    deadline = int(time.time())+600
    frame = dict(contact=str(uuid.uuid4()), instance=str(uuid.uuid4()), recipient=str(uuid.uuid4()), host='sh_'+'0'*64, session='sh_'+'1'*64,
                 resume_thread='a'*64, deadline=time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime(deadline)))
    child = """import json,os,socket,sys,time
from pathlib import Path
ledger,frame=Path(sys.argv[1]),json.loads(sys.argv[2])
line=sys.stdin.buffer.readline()
turns=os.fdopen(int(os.environ['SOHUB_TURNS_FD']),'r+b')
if line!=b'first\\n':
 assert os.environ['SOHUB_DRIVER_HANDOVER']=='1' and json.loads(line)['instance']==frame['instance'] and turns.read()==b'pending reply'
 (ledger.parent/'resumed').write_text('yes')
 sys.exit(0)
sock=socket.socket(socket.AF_UNIX)
path=ledger/(frame['contact']+'.sock')
sock.bind(str(path)); sock.listen()
frame['socket']=[path.stat().st_dev,path.stat().st_ino]
turns.write(b'pending reply'); turns.flush()
os.write(int(os.environ['SOHUB_RECOVERY_FD']),json.dumps(frame).encode()+b'\\n')
time.sleep(60)
"""
    link = [sys.executable,'-IB','-c',child,str(ledger),json.dumps(frame),'until']
    code = """import os,runpy,sys,json
from pathlib import Path
driver=runpy.run_path(sys.argv[1])
link=json.loads(sys.argv[2])
driver['supervise']([sys.executable,'-c','print("first")'],os.environ,link,os.environ,sys.stderr.buffer,lambda:None,lambda:None,int(sys.argv[3]),folder=Path(sys.argv[4]))
"""
    supervisor = subprocess.Popen([sys.executable,'-IB','-c',code,str(Path(__file__).resolve().parents[1]/'scripts/dev/driver.py'),
                                   json.dumps(link),str(deadline),str(folder)],stderr=subprocess.PIPE,start_new_session=True)
    for _ in range(100):
        if (folder/'frame').exists(): break
        real_sleep(.1)
    assert (folder/'frame').stat().st_mode & 0o777 == 0o600 and (folder/'turns').stat().st_mode & 0o777 == 0o600
    recall = driver['recall']
    os.killpg(supervisor.pid,signal.SIGKILL)
    supervisor.wait()
    assert recall(folder,ledger,deadline-1) is None, 'Another deadline'
    (folder/'frame').chmod(0o644)
    assert recall(folder,ledger,deadline) is None, 'Readable by others'
    (folder/'frame').chmod(0o600)
    package = recall(folder,ledger,deadline)
    assert package and not list(ledger.glob('*.sock'))
    with patch('time.sleep',lambda seconds:real_sleep(.015)):
        assert start([],os.environ,link,dict(os.environ,SOHUB_DRIVER_HANDOVER='1'),output,lambda:None,lambda:None,deadline,package,folder=folder)==0
    assert (root/'resumed').exists() and not list(folder.iterdir()), 'Nothing remains after a normal end'
    # A supervisor interruption keeps the same volatile state, unlike
    # a deliberate stop. The child receives TERM and a normal stop uses INT.
    (folder/'frame').write_bytes(b'paired')
    (folder/'turns').write_bytes(b'answer')
    with patch.dict(start.__globals__, _drive=Mock(side_effect=driver['Interrupted'](0))):
        try:
            start([],os.environ,link,os.environ,output,lambda:None,lambda:None,deadline,package,folder=folder)
        except driver['Interrupted']:
            pass
    assert (folder/'turns').read_bytes()==b'answer' and (folder/'frame').read_bytes()==b'paired'
    import subprocess
    with patch.dict(start.__globals__, _drive=Mock(side_effect=subprocess.TimeoutExpired('tmux',12))):
        try:
            start([],os.environ,link,os.environ,output,lambda:None,lambda:None,deadline,package,folder=folder)
        except subprocess.TimeoutExpired:
            pass
    assert (folder/'turns').read_bytes()==b'answer' and (folder/'frame').read_bytes()==b'paired'
    driver['forget'](folder)
    if Path('/run/user',str(os.getuid())).is_dir():
        place = driver['vault']('test-'+uuid.uuid4().hex[:8])
        assert place.stat().st_mode & 0o777 == 0o700
        place.rmdir()
print('Killed supervisor resumed from private memory with its pending reply, normal end forgotten.')
