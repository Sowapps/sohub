# @author Florent HAZARD <f.hazard@sowapps.com>
import json
from pathlib import Path
import runpy
import tempfile

check = runpy.run_path(str(Path(__file__).resolve().parents[1]/'scripts/dev/authority.py'))['check']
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
print('Plan boundary passed.')
