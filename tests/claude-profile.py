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
    args.write_bytes(b'claude\0--session-id\0'+thread.encode()+b'\0')
    scope.update(ROOT=root, ADP=dict(home=lambda:private,binding=lambda d,c:thread),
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
        response = dict(type='assistant',sessionId=thread,cwd=str(root),message=dict(stop_reason='end_turn'))
        for invalid in [dict(sessionId='other'),dict(cwd='/other'),dict(isApiErrorMessage=True),
                        dict(message=dict(stop_reason='tool_use'))]:
            transcript.write_text(json.dumps({**response,**invalid}))
            refused()
        transcript.write_text(json.dumps(response))
        binding = args.read_bytes()
        args.write_bytes(b'claude\0--resume\0other\0')
        refused()
        args.write_bytes(binding)
        prepare()
        cfg = json.loads((links/'adp-claude/config.json').read_text())
        assert (cfg['log'],cfg['actor'],cfg['org'])==(str(transcript),actor,org)
        refused()
print('Initial enrollment, changed client, first response and duplicate refusal passed.')
