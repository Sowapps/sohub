# @author Florent HAZARD <f.hazard@sowapps.com>
"""The choice of suites is safe: nothing that changed is left out, and a retry is always named."""
from pathlib import Path
from unittest.mock import patch
import re
import runpy
import tempfile

ROOT = Path(__file__).resolve().parents[1]
matrix = runpy.run_path(str(ROOT/'scripts/dev/matrix.py'))
review = runpy.run_path(str(ROOT/'scripts/dev/review.py'))
glob = matrix['choose'].__globals__
SHARES, CLIENTS = set(matrix['SHARES']), set(matrix['CLIENTS'])
same = dict(claude='1', codex='2')
proof = dict(revision='a'*40, versions=same)


def choice(mode, files=(), proof=proof, current=same, ancestor=0):
    done = type('Done', (), dict(returncode=ancestor))
    with patch.dict(glob, changed=lambda _: list(files)), patch('subprocess.run', return_value=done):
        return set(matrix['choose'](mode, 'b'*40, proof, current)[0])


everything = SHARES | {'restore', 'console', 'endurance'}
assert choice('release') == everything, 'Covered clients'
assert choice('release', ['web/app.js', 'docs/link.md']) == everything
for reason in (dict(files=['src/Link/TmuxPrompt.php']), dict(files=['scripts/dev/driver.py']), dict(files=['database/044_x.sql']), dict(proof=None),
               dict(current=dict(claude='3', codex='2')), dict(current=dict(claude=None, codex='2')), dict(ancestor=1)):
    assert choice('release', **reason) == everything | CLIENTS, reason
assert choice('stable') == everything | CLIENTS
assert choice('work', ['web/app.js']) == {'archive-web1', 'archive-web2', 'archive-web3', 'archive-phone'}
assert 'terminal' in choice('work', ['src/Link/ClientTurn.php']) and not choice('work', ['README.md'])

# Every former exercise still belongs to one share, and only one.
script = (ROOT/'scripts/dev/acceptance.sh').read_text()
steps = re.findall(r'^    step (.+)$', script, re.M)
assert len(steps) == len(set(steps))+1 and steps.count('php tests/access.php --browser') == 2
for name in ('--late', '--window', '--refresh', '--activity', '--offers', '--sharing', '--alerts', '--mobile', '--forms', '--images', '--quote'):
    assert any(step.endswith('access.php '+name) for step in steps), name

# A failed suite runs again alone. Passing then is unstable, never silent.
calls = []
def fake(suite, env):
    calls.append(suite)
    return suite == 'good' or suite == 'shaky' and calls.count('shaky') == 2
with patch.dict(glob, run=fake):
    assert matrix['execute'](['good', 'shaky', 'bad'], {}) == (['bad'], ['shaky'])

with tempfile.TemporaryDirectory() as work:
    head = 'c'*40
    def log(name, code=0, seconds=9):
        (Path(work)/f'{head[:10]}-{name}-x.log').write_text(f'Start {head} {name}\nEnd {name} {seconds}s exit {code}\n')
    for name in matrix['SHARES']: log(name)
    log('archive-core', seconds=30)
    assert review['outcomes'](Path(work), head)['archive'] == [(30, 0)]
    log('archive-web2', 1)
    assert review['outcomes'](Path(work), head)['archive'] == [(9, 1)]
    (Path(work)/f'{head[:10]}-archive-web2-x.log').unlink()
    assert review['outcomes'](Path(work), head)['archive'] == [(None, None)], 'Missing share'
print('Suite choice, complete shares and named retries passed.')
