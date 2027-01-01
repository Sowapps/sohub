# @author Florent HAZARD <f.hazard@sowapps.com>
"""Replay a lost Foxie decision and a blocked delivery from disk without a transcript."""
import hashlib
import json
from pathlib import Path
import runpy
import subprocess as sp
import tempfile
from unittest.mock import patch

dev = Path(__file__).resolve().parents[1]/'scripts/dev'


def refuses(fn,*args):
    try:
        fn(*args)
    except ValueError:
        return
    raise AssertionError('Expected refusal')


def private(path, data):
    raw = json.dumps(data).encode()
    path.write_bytes(raw)
    path.chmod(0o600)
    return hashlib.sha256(raw).hexdigest()


def replay(folder, head):
    memory = runpy.run_path(str(dev/'memory.py'))
    matrix = runpy.run_path(str(dev/'matrix.py'))
    facts = folder/'facts'
    record = json.loads((facts/'active.json').read_text())
    events = memory['LEDGER']
    def next_work():
        return events['assess'](facts,record,head,'next',now=10,quiet=True)
    assert next_work()==dict(status='start',lot=2)
    refuses(events['assess'],facts,record,head,'close',10,True)
    reviewed = matrix['reviewed']
    css = {'web/theme.css': True}
    refuses(reviewed,folder,facts,record,head,css)
    item = dict(key='foxie',origin='operator',decision='Private connection',source='fixture',
                replaces='none',record='docs/access.md',anchor='Private consent')
    memory['capture'](facts,record,item)
    assert reviewed(folder,facts,record,head,css) is None
    guide = folder/item['record']
    guide.write_text('Different guide')
    refuses(reviewed,folder,facts,record,head,css)
    guide.write_text(item['anchor'])
    files = matrix['diff'](folder,record['base'],head)
    impact = matrix['IMPACT']
    paths = {'src/Application/AssistantRights.php':dict(contract='assistant-rights',reason='Grant change')}
    manifest = dict(baseline=record['baseline'],revision=head,base=record['base'],paths=paths,
                    patch=impact['patch_id'](folder,record['base'],head,paths))
    path = facts/('Fox.'+head+'.impact.json')
    private(path,manifest)
    assert reviewed(folder,facts,record,head,files)[0]=={'foxie-api','foxie-services'}
    authorize = matrix['authorize_group']
    def git(*args):
        return sp.check_output(['git',*args],cwd=folder,text=True).strip()
    with patch.dict(authorize.__globals__,git=git):
        refuses(authorize,folder,facts,record,'archive-web1')
        authorize(folder,facts,record,'foxie-api')
        private(path,{**manifest,'paths':{}})
        refuses(authorize,folder,facts,record,'foxie-api')
    assert next_work()==dict(status='start',lot=2)


with tempfile.TemporaryDirectory() as tmp:
    root = Path(tmp).resolve()
    for name in ('facts','docs','src/Application'):
        (root/name).mkdir(parents=True)
    def commit(*args):
        return sp.check_output(['git','-c','user.name=fixture','-c','user.email=test@example.org',
                                '-c','commit.gpgsign=false','-c','core.hooksPath=/dev/null',*args],
                               cwd=root,text=True).strip()
    commit('init','-q')
    (root/'docs/access.md').write_text('Private consent')
    (root/'.gitignore').write_text('facts/\n')
    commit('add','.')
    commit('commit','-qm','base')
    base = commit('rev-parse','HEAD')
    (root/'src/Application/AssistantRights.php').write_text('fixture')
    commit('add','.')
    commit('commit','-qm','grant')
    head = commit('rev-parse','HEAD')
    groups = [{k:k} for k in ('external','chat','delivery','opening')]
    scope = dict(go='go',source='card',criteria=groups,dependencies=[],
                 card=dict(lots=[dict(name='trial',result='proof',duration='1 min')]*4))
    validate = runpy.run_path(str(dev/'continuation.py'))['validate_new_scope']
    refuses(validate, {k:v for k,v in scope.items() if k!='dependencies'})
    validate(scope)
    baseline = private(root/'facts/Fox.scope.json',scope)
    private(root/'facts/active.json',dict(plan='Fox',approval='GO',scope=['edit'],base=base,
            baseline=baseline,review={'started':1}))
    journal = root/'facts/Fox.events.jsonl'
    events = [dict(status='start',lot=1),dict(status='blocked',id='external',owner='user',
              impact='account',remedy='consent',check='grant'),dict(status='finish',lot=1)]
    journal.write_text(''.join(json.dumps(dict(row,at=2))+'\n' for row in events))
    journal.chmod(0o600)
    replay(root,head)
print('Foxie recovery, omission, independent work and unrelated test refusal passed.')
