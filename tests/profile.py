# @author Florent HAZARD <f.hazard@sowapps.com>
"""Check project selection using synthetic bindings. No operator data or live tmux."""
from pathlib import Path
import runpy
import tempfile
import uuid
from unittest.mock import Mock, patch

profile = runpy.run_path(str(Path(__file__).resolve().parents[1]/'scripts/dev/profile.py'))
env = profile['prepare'].__globals__


def refused(call):
    try:
        call()
    except (ValueError,OSError):
        return
    raise AssertionError('Expected refusal')


with tempfile.TemporaryDirectory() as temp:
    root = Path(temp).resolve()/'main'
    peer = root.parent/'atlas'
    record = peer/'local/supervisor/thread'
    record.parent.mkdir(parents=True)
    thread = str(uuid.uuid4())
    record.write_text(thread)
    with patch.dict(env,ROOT=root):
        assert env['binding']('atlas')==(peer,thread)
        for name in ('main','../atlas','unknown','a/b'):
            refused(lambda:env['binding'](name))
        (peer.parent/'other').symlink_to(peer)
        refused(lambda:env['binding']('other'))
        match = env['match']
        for row in ('%7|12|codex|/other/path|0|0',f'%7|12|codex|{peer}|1|0',f'%7|12|codex|{peer}|0|1'):
            assert match(peer,thread,'bin','mux',row) is None
        look = Mock(return_value=({'client':'codex'},('verified',)))
        with patch.dict(env,match=look), patch.dict(env['checks'],binding=Mock(return_value=('bin','socket','','','actor','org')),
                                                    output=Mock(return_value='atlas')):
            cfg, identity = env['resolve']('atlas','Atlas')
            assert cfg['project']=='Atlas' and identity==('verified',)
            env['checks']['output'].return_value='atlas\natlas'
            refused(lambda:env['resolve']('atlas','Atlas'))
            env['checks']['output'].return_value=''
            refused(lambda:env['resolve']('atlas','Atlas'))
            refused(lambda:env['prepare']('../wrong','atlas','Atlas',False))
print('Project, binding, duplicate, unavailable and paused supervisor checks passed.')
