# @author Florent HAZARD <f.hazard@sowapps.com>
"""Exercise real child pipes, EOF and resumption without credentials, terminals or containers."""
from pathlib import Path
from unittest.mock import Mock, patch
import os
import runpy
import sys
import tempfile
import time

driver = runpy.run_path(str(Path(__file__).resolve().parents[1]/'scripts/dev/driver.py'))
start = driver['supervise']
with tempfile.TemporaryDirectory() as work, tempfile.TemporaryFile() as output:
    marker = Path(work)/'calls'
    recipient = [sys.executable,'-IB','-c',"""
import sys
from pathlib import Path
path=Path(sys.argv[1])
with path.open('a') as log: print('offer',file=log)
if len(path.read_text().splitlines())<2: sys.exit(1)
print('fixture')
""",str(marker)]
    link = [sys.executable,'-IB','-c',"""
import sys
line=sys.stdin.readline()
sys.exit(75 if line=='' else 0 if line=='fixture\\n' else 1)
"""]
    real_sleep = time.sleep
    def exercise(verify, deadline=600, receiver=recipient, consumer=link, package=None):
        with patch('time.sleep',lambda seconds:real_sleep(.015)):
            return start(receiver,os.environ,consumer,os.environ,output,lambda:None,
                         verify,time.time()+deadline,package)
    verify = Mock()
    assert exercise(verify)==0
    assert marker.read_text().splitlines()==['offer','offer']
    verify.assert_called_once()
    marker.unlink()
    try:
        exercise(Mock(side_effect=ValueError('client replaced')))
    except ValueError:
        pass
    else:
        raise AssertionError('Changed target reopened')
    assert marker.read_text().splitlines()==['offer']
    marker.unlink()
    stop = Mock(side_effect=AssertionError('Unexpected recovery'))
    assert exercise(stop,deadline=60)==1
    assert exercise(stop,consumer=[sys.executable,'-IB','-c','import sys; sys.stdin.read(); sys.exit(1)'])==1
    assert exercise(stop,receiver=[sys.executable,'-IB','-c','pass'])==1
    assert exercise(stop,package=b'fixture\n')==0
    print('Interrupted offer retried once. Replacement, expiry, ambiguous exit and prior registration refused.')
