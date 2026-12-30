# @author Florent HAZARD <f.hazard@sowapps.com>
"""Exercise routing with a synthetic caller. No terminal or credentials."""
import io
from contextlib import redirect_stdout
import os
from pathlib import Path
import runpy
import sys
import tempfile
import time
import uuid
from unittest.mock import Mock, patch

agent = runpy.run_path('scripts/dev/agent.py')
call = agent['main']
module = call.__globals__


def refused(function):
    try:
        function()
    except (ValueError, FileNotFoundError):
        return
    raise AssertionError('Expected refusal')


def post():
    with patch.object(sys,'stdin',io.TextIOWrapper(io.BytesIO(b'Approved update'))):
        return call(['post',contact,str(uuid.uuid4()),time.strftime('%Y-%m-%dT%H:%M:%SZ',time.gmtime(time.time()+60))])


os.umask(0o077)
# A relay that died leaves its socket. Only the listening one counts, and two listening ones stay ambiguous.
import socket as sockets
with tempfile.TemporaryDirectory(prefix='sh-') as raw:
    folder, live, dead = Path(raw).resolve(), *(str(uuid.uuid4()) for _ in range(2))
    with sockets.socket(sockets.AF_UNIX) as old:
        old.bind(str(folder/(dead+'.sock')))
        old.listen()
    with sockets.socket(sockets.AF_UNIX) as new, patch.dict(module, select=lambda _:((1,)*6,folder,'log','claude')):
        refused(agent['resolve'])
        new.bind(str(folder/(live+'.sock')))
        new.listen()
        assert agent['resolve']()[1] == live
        with sockets.socket(sockets.AF_UNIX) as other:
            other.bind(str(folder/(str(uuid.uuid4())+'.sock')))
            other.listen()
            refused(agent['resolve'])
with tempfile.TemporaryDirectory() as root:
    directory = Path(root)/"ledger"
    contact = str(uuid.uuid4())
    pin = (1,2,3,4,5,6)
    target = directory,contact,'codex',pin
    with patch.dict(module, candidates=lambda:[(pin,7),(pin,8)]):
        refused(lambda:agent['select']({6}))
        refused(lambda:agent['select']({8}))
    with patch.dict(module, resolve=lambda:target), patch('subprocess.run') as publish:
        def status():
            with redirect_stdout(io.StringIO()) as output:
                assert call(['status'])==0 and not publish.called
            assert contact not in output.getvalue()
            return output.getvalue()
        assert 'requires the local check' in status()
        with patch.dict(module, MCP=True), redirect_stdout(io.StringIO()) as native:
            assert call(['status'])==0 and contact in native.getvalue() and not publish.called
        refused(post)
        refused(lambda:call(['confirm',contact,'post','duplicate']))
        refused(lambda:call(['confirm',str(uuid.uuid4()),'automatic','post']))
        assert call(['confirm',contact,'automatic','post'])==0 and not publish.called
        assert 'routing confirmed' in status()
        publish.return_value.returncode = 0
        assert post()==0 and publish.call_args.args[0][-3]==contact
        assert publish.call_args.kwargs['input']==b'Approved update'
        key=['start',contact,str(uuid.uuid4()),time.strftime('%Y-%m-%dT%H:%M:%SZ',time.gmtime(time.time()+60))]
        def announce(body):
            with patch.object(sys,'stdin',io.TextIOWrapper(io.BytesIO(body))):
                return call(key)
        refused(lambda:announce(b'No estimate'))
        for _ in range(2):
            assert announce(b'Checking recovery\n5 min, finish 10:42')==0
            assert publish.call_args.args[0][-3:]==key[1:]
            assert publish.call_args.kwargs['input']==b'**Checking recovery**\n\n5 min, finish 10:42'
        import subprocess
        publish.side_effect=[subprocess.TimeoutExpired('post',18),subprocess.CompletedProcess([],0)]
        assert announce(b'Checking recovery\n5 min, finish 10:42')==0
        assert publish.call_args_list[-1]==publish.call_args_list[-2]
        publish.side_effect=[subprocess.CompletedProcess([],1),subprocess.CompletedProcess([],0)]
        assert post()==0 and publish.call_args_list[-1]==publish.call_args_list[-2]
        publish.side_effect=[subprocess.CompletedProcess([],3)]
        assert post()==3
        print('Unconfirmed MCP update retried with same key and payload, explicit stop respected')
        with patch.object(time,'sleep') as sleep:
            publish.side_effect=[subprocess.CompletedProcess([],14),subprocess.CompletedProcess([],0)]
            assert post()==0 and publish.call_args_list[-1]==publish.call_args_list[-2]
            sleep.assert_called_once_with(4)
            assert publish.call_args.kwargs['env']['SOHUB_MANAGED_POST']=='1'
            publish.side_effect=[subprocess.CompletedProcess([],70)]
            assert post()==3
            sleep.assert_called_once_with(4)
        print('MCP publisher respected Retry-After and stopped before the original deadline')
        changed=directory,contact,'codex',pin+(9,)
        with patch.dict(module,resolve=Mock(side_effect=[target,target,changed])):
            publish.side_effect=[subprocess.CompletedProcess([],1)]
            refused(lambda:announce(b'Checking recovery\n5 min, finish 10:42'))
        with patch.object(sys,'stdin',io.TextIOWrapper(io.BytesIO(b'{"text":"Download"}'))):
            expiry=time.strftime('%Y-%m-%dT%H:%M:%SZ',time.gmtime(time.time()+23*3600))
            publish.side_effect=[subprocess.CompletedProcess([],0)]
            assert call(['actions',contact,str(uuid.uuid4()),expiry])==0
            assert publish.call_args.args[0][-1]=='--actions'
            refused(lambda:call(['post',contact,str(uuid.uuid4()),expiry]))
        target = changed
        refused(post)
        assert publish.call_count==13
print('Agent routing, wrong caller, wrong answer, changed binding and explicit post passed.')

# Exercise the real PHP command against a local fixture that never admits the
# first write. The driver's only job is to return an explicit delay or receipt.
import json
import socket
import subprocess
with tempfile.TemporaryDirectory(prefix='sh-') as tmp:
    contact,request,accepted = (str(uuid.uuid4()) for _ in range(3))
    command=['php','scripts/publish.php',tmp,contact,request,
             time.strftime('%Y-%m-%dT%H:%M:%SZ',time.gmtime(time.time()+60))]
    with socket.socket(socket.AF_UNIX) as server:
        server.settimeout(8)
        server.bind(tmp+'/'+contact+'.sock')
        server.listen()
        with subprocess.Popen(command,stdin=subprocess.PIPE,stdout=subprocess.PIPE,stderr=subprocess.PIPE) as sender:
            sender.stdin.write(b'Private fixture')
            sender.stdin.close()
            with server.accept()[0] as first:
                payload=first.makefile('rb').readline()
                assert json.loads(payload)['request_id']==request
                started=time.monotonic()
                first.sendall(b'wait 1\n')
            with server.accept()[0] as second:
                assert time.monotonic()-started>=1
                assert second.makefile('rb').readline()==payload
                second.sendall((accepted+'\n').encode())
            assert sender.wait(timeout=5)==0 and accepted.encode() in sender.stdout.read()
        report = dict(text='a\n'*8192, reply=str(uuid.uuid4()), operation=dict(
            state='waiting', percent=50, lot=dict(id=str(uuid.uuid4()), name='Review')))
        command[4] = str(uuid.uuid4())
        with subprocess.Popen([*command,'--operation'],stdin=subprocess.PIPE,stdout=subprocess.PIPE) as sender:
            sender.stdin.write(json.dumps(report).encode())
            sender.stdin.close()
            with server.accept()[0] as link:
                body = json.loads(link.makefile('rb').readline())
                assert body == dict(report, contact=contact, request_id=command[4], expires_at=command[5])
                link.sendall((accepted+'\n').encode())
            assert sender.wait(timeout=5) == 0
        denied = subprocess.run([*command,'--operation'],input=json.dumps(dict(report,actions={})).encode(),
                                capture_output=True, timeout=3)
        assert denied.returncode != 0
        plan = dict(key='T',version=1,title='T',duration='1 h',progress='0',
                    lots=[dict(name='A',result='B',duration='1 h')])
        for revision,heading in [(1,'**Mobile launch**'),(2,'**Mobile launch · version 2**')]:
            proposal=json.loads(module['proposal'](json.dumps(dict(plan,version=revision,title='Mobile launch')).encode()))
            assert proposal['text'].splitlines()[0] == heading
            assert proposal['form'][0]['label'] == 'Plan T · version '+str(revision)
        styled=dict(plan,lots=[dict(plan['lots'][0],style='opening')])
        assert json.loads(module['proposal'](json.dumps(styled).encode()))['form'][0]['plan']==styled
        styled['lots'][0]['style']='unknown'
        refused(lambda: module['proposal'](json.dumps(styled).encode()))
        preview=dict(plan,preview='Review only')
        packed=module['proposal'](json.dumps(dict(plan=preview,reply=str(uuid.uuid4()),message='**Report**',
                                                images=[str(uuid.uuid4())])).encode())
        command[4]=str(uuid.uuid4())
        with subprocess.Popen([*command,'--question'],stdin=subprocess.PIPE,stdout=subprocess.PIPE) as sender:
            sender.stdin.write(packed)
            sender.stdin.close()
            with server.accept()[0] as linked:
                body=json.loads(linked.makefile('rb').readline())
                assert body['form'][0]['plan']==preview
                assert body==dict(json.loads(packed),contact=contact,request_id=command[4],expires_at=command[5])
                linked.sendall((accepted+'\n').encode())
            assert sender.wait(timeout=5)==0 and accepted.encode() in sender.stdout.read()
print('Local publisher delayed the exact original bytes before reconnecting')
