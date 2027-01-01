# @author Florent HAZARD <f.hazard@sowapps.com>
"""Fake policy and host endpoints only."""
from contextlib import redirect_stderr, redirect_stdout
import io
import os
from pathlib import Path
import runpy
import subprocess as sp
import tempfile
from unittest.mock import patch

tool = runpy.run_path(str(Path(__file__).resolve().parents[1]/'scripts/dev/preflight.py'))
policy = tool['policy']
command = tool['CALLS']['session status']
calls = []
def answer(argv, **kwargs):
    assert argv[:3]==['codex','execpolicy','check']
    assert argv[-4:]==['--',*command]
    assert kwargs['timeout']<=3 and kwargs['stdin']==sp.DEVNULL
    calls.append(argv)
    return sp.CompletedProcess(argv,0,raw)
for raw, expected in ((b'{}','unknown'),(b'not-json','unknown'),(b'[]','unknown'),
                      (b'{"decision":"prompt"}','prompt'),(b'{"decision":"forbidden"}','forbidden'),
                      (b'{"decision":"allow"}','allow')):
    assert policy(command,['scope.rules'],answer)==expected
assert policy(command,[],answer)=='unknown' and len(calls)==6
def failure(argv, **kwargs):
    raise sp.TimeoutExpired(argv,3,stderr=b'private')
assert policy(command,['scope.rules'],failure)=='unknown'
observed=[]
def diagnostic(action):
    observed.append(action)
    if len(observed)==1:
        failure(action)
    return 'available'
out=io.StringIO()
with redirect_stdout(out):
    assert tool['live'](diagnostic)==1
assert observed==['sessions','queue','revision']
assert 'private' not in out.getvalue() and 'session status unavailable' in out.getvalue()

observe = tool['observe']
with patch.object(sp, 'Popen') as launch, tempfile.TemporaryDirectory() as folder:
    def refused(action):
        try:
            observe(action)
        except ValueError:
            return
        raise AssertionError('Unexpected diagnostic')

    for action in ('provision','bash -c true','queue; true'):
        refused(action)
    with patch.dict(observe.__globals__, ROOT=Path(folder)):
        refused('sessions')
        link = Path(folder)/tool['HOST_SCRIPT']
        link.parent.mkdir(parents=True)
        link.symlink_to(tool['ROOT']/tool['HOST_SCRIPT'])
        refused('sessions')
    launch.assert_not_called()
    job = launch.return_value.__enter__.return_value
    job.returncode = 0
    job.communicate.return_value = ('ready', None)
    assert observe('sessions')=='ready'
    assert launch.call_args.args[0]==list(command)
    assert launch.call_args.kwargs['stdin']==sp.DEVNULL and launch.call_args.kwargs['start_new_session']
    job.communicate.assert_called_once_with(timeout=6)
    job.returncode = None
    job.pid = 321
    for failure_case in (sp.TimeoutExpired(command,6), KeyboardInterrupt()):
        job.communicate.side_effect = failure_case
        with patch('os.killpg') as stop, patch('time.sleep'):
            try:
                observe('revision')
            except type(failure_case):
                pass
            else:
                raise AssertionError('Interruption swallowed')
            assert stop.call_count==2 and all(c.args[0]==321 for c in stop.call_args_list)
            job.wait.assert_called_once_with()
            job.wait.reset_mock()
print('Fixed policy checks and continuation after an optional timeout passed.')

adp = runpy.run_path(str(tool['ROOT']/'scripts/dev/adp.py'))
session_tools = tool['session_tools']
inventory = runpy.run_path(str(tool['ROOT']/'scripts/dev/mcp-policy.py'))['TOOLS']
assert 'sohub_reception' in inventory and len(set(inventory)) == len(inventory)


def report(parent):
    out = io.StringIO()
    with patch.dict(session_tools.__globals__,parent_client=lambda:parent), redirect_stderr(out), redirect_stdout(out):
        session_tools()
    assert 'private' not in out.getvalue()
    return out.getvalue()


with tempfile.TemporaryDirectory() as home, patch.dict(os.environ, CODEX_HOME=home, CLAUDE_CONFIG_DIR=home):
    assert 'unavailable' in report((None,[]))
    with redirect_stderr(io.StringIO()):
        codex = adp['codex_command']('private')
        claude = ['claude',*adp['claude_mcp'](),'--resume','private',*adp['mcp_permissions']('claude')]
    for name, argv in (('codex',codex),('claude',claude)):
        assert 'missing' in report((name,[name,'--resume','private']))
        value = report((name,argv))
        assert f'bridge lists {len(inventory)} tools' in value and 'missing' not in value and 'verify access' in value
        redirected = [arg.replace('sohub-mcp.py','other.py') for arg in argv]
        assert 'missing' in report((name,redirected))
    assert 'missing' in report(('codex',[*codex,'-c','mcp_servers.sohub_session.enabled=false']))
    assert 'missing' in report(('claude',[*claude,'--disallowedTools','mcp__sohub-session']))
    assert 'missing' in report(('claude',claude[:-1]))
    (Path(home)/'config.toml').write_text('[mcp_servers.sohub_session]\nargs=["another checkout"]\n')
    assert 'missing' in report(('codex',codex))
print('Supervisor launch, absent permission, redirected bridge and conflicting live arguments distinguished.')
