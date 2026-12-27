# @author Florent HAZARD <f.hazard@sowapps.com>
import json
from pathlib import Path
import runpy
import tempfile

tools = runpy.run_path(str(Path(__file__).resolve().parents[1]/'scripts/dev/authority.py'))
check = tools['check']
source = "    private const string VERSION = 'v1.0.0-r3';"
tools['check_client_version'](source,'v1.0.0-r3')
for broken in ('',source.replace('r3','r2'),source+'\n'+source):
    try:
        tools['check_client_version'](broken,'v1.0.0-r3')
    except ValueError:
        continue
    raise AssertionError('Stale or ambiguous web version')
print('Approved version and stale client refusal passed.')
with tempfile.TemporaryDirectory() as tmp:
    directory = Path(tmp)
    path = directory/'active.json'
    data = dict(plan='sample',approval='GO',evidence='example',version='v1.0.0-r3',base='a'*40,scope=['edit','deploy'])
    def denied(action):
        try:
            check(directory,action,'b'*40)
        except (ValueError,KeyError):
            return
        raise AssertionError(action)
    denied('edit')
    path.write_text(json.dumps(data))
    path.chmod(0o600)
    assert check(directory,'edit','a'*40)==data
    denied('deploy')
    denied('publish')
    path.write_text(json.dumps(dict(data,verified='b'*40)))
    denied('deploy')
    review = dict(revision='a'*40, alternative='simpler option', observation='measured result',
                  independent='second review', counterexample='refusal exercised')
    path.write_text(json.dumps(dict(data,verified='b'*40,review=review)))
    denied('deploy')
    review['revision']='b'*40
    path.write_text(json.dumps(dict(data,verified='b'*40,review=review)))
    check(directory,'deploy','b'*40)
    path.write_text(json.dumps(dict(data,approval='proposed')))
    denied('edit')
    assert not tools['standing'](directory,'extend')
    record = directory/'standing.json'
    record.write_text(json.dumps(dict(extend='Operator, 25 December',deploy='never',backup=' ')))
    record.chmod(0o600)
    assert tools['standing'](directory,'extend')
    assert not any(tools['standing'](directory,name) for name in ('deploy','backup','publish'))
    record.chmod(0o644)
    assert not tools['standing'](directory,'extend')
    commit = 'c'*40
    named = dict(data,tags={'v1.0.0-r3':commit})
    tools['check_tag'](named,'v1.0.0-r3',commit)
    for record,name,target in ((data,'v1.0.0-r3',commit),(named,'v1.0.0',commit),(named,'v1.0.0-r3','b'*40),
                               (dict(data,tags={'v1.0.0-r3':'c'*10}),'v1.0.0-r3','c'*10)):
        try:
            tools['check_tag'](record,name,target)
        except ValueError:
            continue
        raise AssertionError('Unnamed tag or different commit')
print('Plan boundary passed.')

adp = runpy.run_path(str(Path(__file__).resolve().parents[1]/'scripts/dev/adp.py'))
from unittest.mock import patch
from uuid import uuid4
import subprocess as sp
card = dict(contact=str(uuid4()),message_id=str(uuid4()))
sample = dict(approval='GO',scope=['mobile'],keyboard_card=card)
assert adp['card_intent'](dict(approval='GO')) is None
for case in [dict(sample,approval='pending'),dict(sample,scope=[]),dict(sample,keyboard_card={}),
             dict(sample,keyboard_card=dict(card,message_id='latest'))]:
    try:
        adp['card_intent'](case)
        raise AssertionError('Invalid closure intent')
    except ValueError:
        pass
with patch.object(sp,'run',return_value=sp.CompletedProcess([],0)) as run:
    intent = adp['card_intent'](sample)
    adp['settle_card'](intent)
    assert run.call_args.args[0][-4:]==['resolve',card['contact'],intent['request'],intent['expires_at']]
    assert json.loads(run.call_args.kwargs['input'])==dict(message_id=card['message_id'],resolution='handled')
print('Exact operator card and refusal of ambiguous keyboard decisions passed.')
