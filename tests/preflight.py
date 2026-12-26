# @author Florent HAZARD <f.hazard@sowapps.com>
"""Fake policy and host endpoints only."""
from contextlib import redirect_stdout
import io
from pathlib import Path
import runpy
import subprocess as sp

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
def diagnostic(argv, **kwargs):
    assert kwargs['stdin']==sp.DEVNULL and kwargs['timeout']<=6
    observed.append(argv[-1])
    if len(observed)==1:
        failure(argv)
    return sp.CompletedProcess(argv,0,'available')
out=io.StringIO()
with redirect_stdout(out):
    assert tool['live'](diagnostic)==1
assert observed==['sessions','queue','revision']
assert 'private' not in out.getvalue() and 'session status unavailable' in out.getvalue()
print('Fixed policy checks and continuation after an optional timeout passed.')
