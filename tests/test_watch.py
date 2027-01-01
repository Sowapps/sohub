# @author Florent HAZARD <f.hazard@sowapps.com>
import json
import subprocess as sp
import sys
from unittest.mock import Mock
from pathlib import Path
import runpy
import tempfile

watch = runpy.run_path(str(Path(__file__).resolve().parents[1]/'scripts/dev/watch.py'))
record = dict(plan='PLAN',holder='codex',baseline='original',
              review=dict(started=1,budget=dict(fresh=100,calls=50,output=100,percent=80)))
with tempfile.TemporaryDirectory() as tmp:
    directory = Path(tmp).resolve()
    active = directory/'active.json'
    active.write_text(json.dumps(record))
    active.chmod(0o600)
    observe = watch['observe']
    assert observe(directory,record,True,1200)=='running'
    assert observe(directory,record,True,1201)=='stalled'
    assert observe(directory,record,False,4)=='exited'
    with sp.Popen([sys.executable,'-c','pass']) as child:
        watch['monitor'](directory,record,child.pid)
    (directory/'docs').mkdir()
    guide = directory/'docs/agent.md'
    guide.write_text('Read guide')
    for mode in ('post','automatic'):
        status = f'Paired contact: test\nRead {guide} and confirm this contact with sohub_route using final={mode}.'
        call = Mock(side_effect=[dict(isError=False,content=[dict(text=status)]),dict(isError=False)])
        assert watch['automatic_route'](directory,call,'test') == (mode=='automatic')
        assert call.call_count == (2 if mode=='automatic' else 1)
    watch['alert'](directory,record,'stalled')
    assert (directory/'PLAN.alarm').read_text().startswith('exited ')
    active.write_text(json.dumps(dict(record,baseline='replacement')))
    assert observe(directory,record,False,1201)=='closed'
    report = dict(gaps=[],total=dict(fresh=79,calls=0,output=0))
    watch['check_capacity'](report,record)
    report['total']['fresh'] = 80
    try:
        watch['check_capacity'](report,record)
    except ValueError:
        pass
    else:
        raise AssertionError('No remaining reserve')
print('Continuity checks passed.')
