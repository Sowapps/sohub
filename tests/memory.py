# @author Florent HAZARD <f.hazard@sowapps.com>
"""An isolated decision survives resumption. Lost or stale evidence stops delivery."""
from pathlib import Path
import tempfile
import json
import runpy
from contextlib import redirect_stdout
from io import StringIO

memory = runpy.run_path(str(Path(__file__).resolve().parents[1]/'scripts/dev/memory.py'))


def refused(fn, *args):
    try:
        fn(*args)
    except ValueError:
        return
    raise AssertionError('Expected refusal')


with tempfile.TemporaryDirectory() as tmp:
    root = Path(tmp).resolve()
    (root/'docs').mkdir()
    guide = root/'docs/guide.md'
    rec = dict(plan='VIS',baseline='abc',review={})
    item = dict(key='timing',origin='operator',decision='keep checks running',source='fixture',
                replaces='none',record='docs/guide.md',anchor='Investigate long tests')
    def check(root,directory,record):
        memory['check'](root,directory,record,None)
    capture = memory['capture']
    refused(check,root,root,rec)
    capture(root,rec,item)
    capture(root,rec,item)
    assert memory['history'](root,rec) == [item]
    refused(capture,root,rec,dict(item,source='changed'))
    for changes in (dict(key='none'),dict(key='x1',replaces='x1'),
                    dict(key='x1',replaces='timing',origin='proposal')):
        refused(capture,root,rec,{**item,**changes})
    def seal():
        rec['review']['decision_digest'] = memory['digest'](memory['journal'](root,rec).read_bytes())
    seal()
    refused(check,root,root,rec)
    guide.write_text(item['anchor'])
    check(root,root,rec)
    for text in ('## '+item['anchor'],item['anchor']+'\n'+item['anchor']):
        guide.write_text(text)
        refused(check,root,root,rec)
    guide.write_text(item['anchor'])
    refused(memory['check'],root,root,rec,'a'*40)
    next_item = dict(item,key='updated',replaces='timing',anchor='Keep useful checks running')
    capture(root,rec,next_item)
    guide.write_text(next_item['anchor'])
    refused(check,root,root,rec)
    seal()
    check(root,root,rec)
    def archive_report():
        output = StringIO()
        with redirect_stdout(output):
            memory['previous_intake'](root,root)
        return output.getvalue()
    assert 'UNRESOLVED journal VIS' in archive_report()
    archive = root/'VIS.suspended.json'
    archive.write_text('{}')
    archive.chmod(0o600)
    assert 'UNRESOLVED archive VIS' in archive_report()
    scope = root/'VIS.scope.json'
    scope.write_text(json.dumps(dict(go='GO',source='fixture',criteria=[{'x':'check'}],
                                    card={'lots':[dict(name='Demo',duration='1 min',result='test')]})))
    scope.chmod(0o600)
    archived = dict(rec, baseline=memory['digest'](scope.read_bytes()))
    archive.write_text(json.dumps(archived))
    assert 'UNRESOLVED archive VIS' in archive_report()  # different baseline
    valid = dict(archived,plan='OTHER')
    (root/'OTHER.scope.json').hardlink_to(scope)
    other = root/'OTHER.closed.json'
    other.write_text(json.dumps(valid))
    other.chmod(0o600)
    capture(root,valid,item)
    assert 'REVIEW OTHER timing' in archive_report()
    guide.write_text(item['anchor'])
    assert 'OTHER closed 1 decisions 0 references' in archive_report()
    resumed = root/'OTHER.superseded.json'
    resumed.hardlink_to(other)
    assert 'UNRESOLVED archive OTHER' in archive_report()
    other.unlink()
    assert 'OTHER superseded 1 decisions 0 references' in archive_report()
    guide.write_text(next_item['anchor'])
    assert not (root/'active.json').exists()
    log = memory['journal'](root,rec)
    log.write_bytes(log.read_bytes().splitlines(keepends=True)[1])
    refused(check,root,root,rec)
print('Decision reconciliation and interruption passed.')
