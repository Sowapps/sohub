#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Three action tools on pinned adapters. No listening service, credentials, or external access."""
import io
import json
from pathlib import Path
import runpy
import subprocess
import time
import uuid
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[1]
bridge = runpy.run_path(str(ROOT/'scripts/dev/sohub-mcp.py'))
agent = runpy.run_path(str(ROOT/'scripts/dev/agent.py'))
standalone = runpy.run_path(str(ROOT/'scripts/remote/claude-channel.py'))
remote = runpy.run_path(str(ROOT/'scripts/remote/exchange.py'))
workstation = runpy.run_path(str(ROOT/'scripts/remote/workstation.py'))


def uid():
    return str(uuid.uuid4())


contact, reply, peer, task_id, file_id = (uid() for _ in range(5))
deadline = remote['stamp'](time.time()+120)
definition = dict(key='report',version=1,title='Report',description='Last month',cancellable=True,
                  icon='sheet',display='icon',
                  form=[dict(id='period',label='Period',required=True,kind='text')])
update = dict(task_id=task_id,state='running',expected_revision=1)
read = dict(task_id=task_id)
routes = dict(request=uid(),expires_at=deadline)
tools = [('sohub_declare','declare',dict(definition,**routes)),
         ('sohub_tasks','tasks',read),
         ('sohub_task_update','task-update',dict(update,**routes,))]


def response(kind):
    if kind=='tasks':
        return dict(actions=[],items=[dict(id=task_id,message_id=reply,input_files=[file_id])])
    if kind=='declare':
        return dict(id=uid(),revision=1,key='report',version=1,withdrawn=False)
    return dict(id=task_id,revision=2,state='running',claimed=True)


observed = []


def socket_exchange(ledger, target, raw, expected, task_call):
    assert target==contact and raw.endswith(b'\n') and not expected
    kind, intent = task_call
    assert json.loads(raw)==dict(contact=contact,task=kind,arguments=intent)
    observed.append(kind)
    if kind=='declare':
        assert intent['input']==definition
    if kind=='task-update':
        assert intent['input']==dict(task_id=task_id,state='running') and intent['expected_revision']==1
    remote['task_receipt'](kind,intent,response(kind))
    return 0


def run(argv,raw):
    kind, target, *write = argv
    code = agent['task'](None,target,kind,json.loads(raw),*write)
    return code,json.dumps(response(kind))


def invoke(name, **args):
    return bridge['call'](name,dict(contact=contact,**args))


with patch.dict(bridge['call'].__globals__,run=run), patch.dict(agent['task'].__globals__,exchange=socket_exchange):
    for tool,kind,params in tools:
        assert not invoke(tool,**params)['isError']
    assert invoke('sohub_declare',**routes,**definition,command='ignored')['isError']
    assert invoke('sohub_declare',**routes,**definition,withdraw=True)['isError']
    assert invoke('sohub_declare',**routes,**dict(definition,version=True))['isError']
    for changed in [dict(display='html'),dict(icon='<svg>'),dict(icon=None)]:
        assert invoke('sohub_declare',**routes,**dict(definition,**changed))['isError']
    assert invoke('sohub_declare',**routes,**{k:v for k,v in definition.items() if k!='icon'})['isError']
    assert invoke('sohub_tasks',**read,cursor=uid())['isError']
    assert invoke('sohub_task_update',**routes,**dict(update,state='completed'))['isError']
    assert invoke('sohub_task_update',**routes,**dict(update,state='question'))['isError']
    assert invoke('sohub_task_update',**routes,**dict(update,expected_revision=False))['isError']
    assert observed==['declare','tasks','task-update']
with patch.dict(bridge['call'].__globals__,run=lambda *_: (_ for _ in ()).throw(subprocess.TimeoutExpired('fixture',1))):
    lost = invoke('sohub_task_update',**routes,**update)
    assert lost['isError'] and 'Do not execute or replay' in lost['content'][0]['text']

calls = []


def gateway(op,intent):
    calls.append((op,intent))
    kind, = [name for name,route in remote['TASK_ROUTES'].items() if route==op]
    if kind=='declare':
        assert intent['input']==definition
    if kind=='tasks':
        assert intent==dict(read,message_id=reply)
    if kind=='task-update':
        assert intent['input']['message_id']==reply
    result = dict(result=response(kind))
    if kind!='tasks':
        result['request_id']=intent['request_id']
    return result


exchange = remote['Exchange'](gateway,contact,uid(),uid())
channel = standalone['Channel'](io.BytesIO(),exchange)
channel.seen={reply:'mobile',peer:'peer'}
for tool,kind,params in tools:
    for source in [peer,uid(),reply]:
        assert channel.call(tool,dict(params,reply=source))['isError']
assert not calls
exchange.state['replies']=[reply]
for tool,kind,params in tools:
    assert not channel.call(tool,dict(params,reply=reply))['isError']
assert [op for op,_ in calls]==list(remote['TASK_ROUTES'].values())
assert channel.task_files=={reply:(file_id,)} and not channel.answer_ids
assert channel.call('sohub_tasks',dict(reply=reply))['isError']
assert channel.call('sohub_tasks',dict(reply=reply,action_id=uid()))['isError']
assert channel.call('sohub_task_update',dict(reply=reply,**routes,**update,target=uid()))['isError']
assert channel.call('sohub_declare',dict(reply=reply,**routes,**definition,withdraw=True))['isError']
assert channel.call('sohub_declare',dict(reply=reply,**routes,**dict(definition,display='url')))['isError']
for presentation in ({},{'icon':'moon','display':'icon_text'}):
    legacy = {key:value for key,value in definition.items() if key not in ('icon','display')}
    legacy.update(presentation)
    assert remote['task_request']('declare',legacy,routes['request'],deadline)['input']==legacy

# Neither a workstation timeout nor a changed response can authorize a second claim.
class Lost:
    attempts=0

    def call(self, operation, params):
        self.attempts+=1
        raise OSError()


station = workstation['Workstation'].__new__(workstation['Workstation'])
station.gateway=Lost()
try:
    station.call('tasks.update.v1',calls[-1][1])
    raise AssertionError('Expected loss')
except OSError:
    assert station.gateway.attempts==1

for kind,request,bad in [('tasks',calls[1][1],dict(actions=[],items=[dict(id=task_id,message_id=uid())])),
                         ('task-update',calls[2][1],dict(response('task-update'),revision=3))]:
    try:
        remote['task_receipt'](kind,request,bad)
        raise AssertionError('Mismatched receipt')
    except ValueError:
        pass

print('Session tools, closed schemas, channel parent, attachment provenance and lost claim passed.')


def recover_consultation():
    """Recreate the stdio bridge between requests. The task store survives, no reader gets the missing claim."""
    events = []
    current = dict(id=uid(),action_id=uid(),key='night-plan',version=1,revision=1,message_id=uid(),state='recorded')

    def exchange(argv, raw):
        operation, target, *write = argv
        assert target == contact and operation in ('tasks','task-update')
        events.append(operation)
        if operation=='tasks':
            assert not write and json.loads(raw)=={'task_id': current['id']}
            return 0,json.dumps(dict(actions=[],items=[current]))
        assert json.loads(raw)==dict(task_id=current['id'],state='running',expected_revision=1)
        assert current['state']=='recorded'
        if events.count(operation)==1:
            return 1,'Refused'
        current.update(state='running',revision=2)
        raise subprocess.TimeoutExpired('fixture',1)

    def fresh(tool, **params):
        call = runpy.run_path(str(ROOT/'scripts/dev/sohub-mcp.py'))['call']
        with patch.dict(call.__globals__,run=exchange):
            return call('sohub_'+tool,dict(contact=contact,task_id=current['id'],**params))

    def read_only():
        response = fresh('tasks')
        assert not response['isError']
        return json.loads(response['content'][0]['text'])['items'][0]

    initial = read_only()
    assert initial==current
    for reason in ('Refused','Do not execute or replay'):
        attempt = fresh('task_update',request=uid(),expires_at=deadline,state='running',expected_revision=1)
        assert attempt['isError'] and reason in attempt['content'][0]['text']
        reread = read_only()
        assert reread==current and 'claimed' not in reread
        assert reread['state']==('recorded' if reason=='Refused' else 'running')
    assert events==['tasks','task-update','tasks','task-update','tasks']


recover_consultation()
print('Fresh bridge recovered night consultation after denial and interruption without an automatic write.')
