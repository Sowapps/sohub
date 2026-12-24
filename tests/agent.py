# @author Florent HAZARD <f.hazard@sowapps.com>
"""Exercise routing with a synthetic caller. No terminal or credentials."""
import io
from contextlib import redirect_stdout
import os
from pathlib import Path
import runpy
import sys
import tempfile
import time
import uuid
from unittest.mock import patch

agent = runpy.run_path('scripts/dev/agent.py')
call = agent['main']
module = call.__globals__


def refused(function):
    try:
        function()
    except (ValueError, FileNotFoundError):
        return
    raise AssertionError('Expected refusal')


def post():
    with patch.object(sys,'stdin',io.TextIOWrapper(io.BytesIO(b'Approved update'))):
        return call(['post',contact,str(uuid.uuid4()),time.strftime('%Y-%m-%dT%H:%M:%SZ',time.gmtime(time.time()+60))])


os.umask(0o077)
with tempfile.TemporaryDirectory() as root:
    directory = Path(root)/"ledger"
    contact = str(uuid.uuid4())
    pin = (1,2,3,4,5,6)
    target = directory,contact,'codex',pin
    with patch.dict(module, candidates=lambda:[(pin,7),(pin,8)]):
        refused(lambda:agent['select']({6}))
        refused(lambda:agent['select']({8}))
    with patch.dict(module, resolve=lambda:target), patch('subprocess.run') as publish:
        def status():
            with redirect_stdout(io.StringIO()) as output:
                assert call(['status'])==0 and not publish.called
            assert contact not in output.getvalue()
            return output.getvalue()
        assert 'requires the local check' in status()
        refused(post)
        refused(lambda:call(['confirm',contact,'post','duplicate']))
        refused(lambda:call(['confirm',str(uuid.uuid4()),'automatic','post']))
        assert call(['confirm',contact,'automatic','post'])==0 and not publish.called
        assert 'routing confirmed' in status()
        publish.return_value.returncode = 0
        assert post()==0 and publish.call_args.args[0][-3]==contact
        assert publish.call_args.kwargs['input']==b'Approved update'
        target = directory,contact,'codex',pin+(9,)
        refused(post)
        assert publish.call_count==1
print('Agent routing, wrong caller, wrong answer, changed binding and explicit post passed.')
