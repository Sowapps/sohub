# @author Florent HAZARD <f.hazard@sowapps.com>
"""The choice of suites is safe: nothing that changed is left out, and a retry is always named."""
from pathlib import Path
from unittest.mock import Mock, patch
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

with tempfile.TemporaryDirectory() as shared:
    lock = matrix['exclusive_release']
    with lock(shared):
        try:
            with lock(shared):
                raise AssertionError('Two full runs entered the same project')
        except SystemExit as error:
            assert 'already active' in str(error)
    with lock(shared):
        pass


def choice(mode, files=(), proof=proof, current=same, ancestor=0):
    done = type('Done', (), dict(returncode=ancestor))
    with patch.dict(glob, changed=lambda _: list(files)), patch('subprocess.run', return_value=done):
        return set(matrix['choose'](mode, 'b'*40, proof, current)[0])


application = SHARES | {'endurance'}
everything = application | {'restore', 'console'}
assert choice('release') == application and choice('release', ['scripts/dev/console.py']) == application | {'console'}
assert choice('release', ['web/app.js', 'src/Http/Web.php', 'docs/link.md']) == application
for name in ['tests/capture.cjs', 'tests/terminal.php', 'tests/terminal.py', 'tests/channel.php', 'tests/test_channel.py',
             'tests/peers.cjs', 'src/Infrastructure/AgentDialogues.php']:
    assert choice('release', [name]) == application | CLIENTS, name
for reason in (dict(files=['src/Link/TmuxPrompt.php']), dict(files=['src/Infrastructure/HostLink.php']), dict(files=['scripts/dev/driver.py']), dict(proof=None),
               dict(current=dict(claude='3', codex='2')), dict(current=dict(claude=None, codex='2')), dict(ancestor=1)):
    assert choice('release', **reason) == application | CLIENTS, reason
assert choice('stable') == everything and choice('stable', ['src/Link/ClientTurn.php']) == everything | CLIENTS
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
def fake(suite, env, head):
    calls.append(suite)
    return suite == 'good' or suite == 'shaky' and calls.count('shaky') == 2
with patch.dict(glob, run=fake):
    assert matrix['execute'](['good', 'shaky', 'bad'], {}, 'd'*40) == (['bad'], ['shaky'])

# Each terminal suite already launches its own group of clients.
pools = Mock(wraps=glob['ThreadPoolExecutor'])
with patch.dict(glob, run=lambda *_: True, ThreadPoolExecutor=pools):
    for jobs, limits in ((['codex','claude','archive-web1'], [1,1]), (['archive-web1','archive-web2'], [1,2])):
        pools.reset_mock()
        assert matrix['execute'](jobs, {}, 'd'*40) == ([],[])
        assert [invocation.args[0] for invocation in pools.call_args_list] == limits

calls.clear()
with patch.dict(glob, run=fake):
    assert matrix['execute'](['good','terminal'], {}, 'e'*40) == (['terminal'], [])
    assert calls == ['terminal','good','terminal']

# A runner that stops before writing its record proves nothing, even beside an older success.
with tempfile.TemporaryDirectory() as work:
    folder, head = Path(work), 'd'*40
    old = folder/f'{head[:10]}-restore-old.log'
    old.write_text(f'Start {head} restore\nEnd restore 3s exit 0\n')
    def silent(*args, **kwargs):
        return type('Done', (), dict(returncode=0))
    def written(revision, code=0):
        def act(*args, **kwargs):
            (folder/f'{head[:10]}-restore-{revision[:3]}{code}.log').write_text(f'Start {revision} restore\nEnd restore 3s exit {code}\n')
            return type('Done', (), dict(returncode=code))
        return act
    with patch.dict(glob, CHECKS=folder):
        for action, good in ((silent, False), (written('e'*40), False), (written(head, 1), False), (written(head), True)):
            with patch('subprocess.run', action):
                assert matrix['run']('restore', {}, head) is good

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
    log('archive')
    assert review['outcomes'](Path(work), head)['archive'] == [(9, 0)]
    log('archive-web2', 1)
    assert review['outcomes'](Path(work), head)['archive'][-1] == (9, 1), 'A failed share stays visible'
print('Suite choice, complete shares and named retries passed.')
