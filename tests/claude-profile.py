#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Exercise first enrollment from synthetic data, without reading a native session."""
from pathlib import Path
import json
import runpy
import tempfile
import uuid
from unittest.mock import patch

source = Path(__file__).resolve().parents[1]
tools = runpy.run_path(str(source/'scripts/dev/claude-profile.py'))
prepare = tools['prepare']
scope = prepare.__globals__


def refused():
    try:
        prepare()
    except (ValueError,FileNotFoundError):
        return
    raise AssertionError('Expected refusal')


with tempfile.TemporaryDirectory() as work:
    root = Path(work)
    private = root/'local/supervisor'
    private.mkdir(parents=True)
    links = root/'links'
    thread = str(uuid.uuid4())
    transcript = root/'.claude/projects/fixture'/(thread+'.jsonl')
    transcript.parent.mkdir(parents=True)
    proc = root/'proc/123'
    proc.mkdir(parents=True)
    binary = root/'claude'
    (proc/'cwd').symlink_to(root)
    (proc/'exe').symlink_to(binary)
    args = proc/'cmdline'
    (private/'claude-lead.json').write_text(json.dumps(dict(thread=thread,model='opus',effort='high')))
    (private/'claude-lead.json').chmod(0o600)
    args.write_bytes(b'claude\0--session-id\0'+thread.encode()+b'\0--model\0opus\0--effort\0high\0')
    scope.update(ROOT=root, ADP=dict(scope['ADP'],home=lambda:private,binding=lambda d,c:thread,
                    running_claude=scope['ADP']['running_claude']),
                 LINK=dict(BASE=links,identity=lambda cfg:('example',),
                           exclusive=lambda n,c:None,
                           load=lambda n:json.loads((links/n/'config.json').read_text())))
    actor, org = str(uuid.uuid4()), str(uuid.uuid4())
    probe = dict(binding=lambda:('','','','',actor,org))
    def path(*args):
        return root.joinpath('proc',*args[1:]) if args[0]=='/proc' else Path(*args)
    path.home = lambda:root
    with patch.dict(scope,Path=path), patch('shutil.which',return_value=str(binary)), \
            patch('subprocess.run'), patch('subprocess.check_output',return_value='%0 123'), \
            patch('runpy.run_path',return_value=probe):
        refused()
        response = dict(type='assistant',sessionId=thread,cwd=str(root),message=dict(stop_reason='end_turn',model='claude-opus-1'))
        for invalid in [dict(sessionId='other'),dict(message=dict(stop_reason='end_turn',model='claude-other-1')),dict(cwd='/other'),dict(isApiErrorMessage=True),
                        dict(message=dict(stop_reason='tool_use'))]:
            transcript.write_text(json.dumps({**response,**invalid}))
            refused()
        transcript.write_text(json.dumps(response))
        binding = args.read_bytes()
        args.write_bytes(b'claude\0--resume\0other\0')
        refused()
        args.write_bytes(binding.replace(b'high',b'medium'))
        refused()
        args.write_bytes(binding)
        prepare()
        cfg = json.loads((links/'claude-lead/config.json').read_text())
        assert (cfg['log'],cfg['actor'],cfg['org'])==(str(transcript),actor,org)
        refused()
print('Initial enrollment, changed client, first response and duplicate refusal passed.')

with tempfile.TemporaryDirectory() as work, patch.object(Path,'home',return_value=Path(work)):
    home = Path(work)
    versions = home/'.local/share/claude/versions'
    versions.mkdir(parents=True)
    old, current = versions/'2.1.347', versions/'2.1.358'
    old.touch(mode=0o700)
    current.touch(mode=0o700)
    proc = home/'42'
    proc.mkdir()
    (proc/'cwd').symlink_to(home)
    (proc/'exe').symlink_to(old)
    (proc/'stat').write_text('42 (claude) '+'0 '*19+'123')
    record = home/'.claude/sessions/42.json'
    record.parent.mkdir(parents=True)
    record.touch(mode=0o600)
    state = dict(pid=42,version=old.name,cwd=str(home),sessionId=thread,procStart='123')
    live = tools['ADP']['running_claude']
    for change in (dict(pid=1),dict(version=current.name),dict(cwd='/other'),
                   dict(sessionId='other'),dict(procStart='321'),{}):
        record.write_text(json.dumps({**state,**change}))
        assert live(proc,thread,home,current) == (not change)
    old.chmod(0o722)
    assert not live(proc,thread,home,current)
print('Upgraded command, original client, PID reuse and unrelated session checks passed.')
assert runpy.run_path(str(Path(__file__).resolve().parents[1]/'scripts/dev/adp.py'))['WINDOW'] == ['--autocompact','1000000'], 'The launcher keeps the one-million-token window'
