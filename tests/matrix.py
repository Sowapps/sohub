# @author Florent HAZARD <f.hazard@sowapps.com>
"""The choice of suites is safe: nothing that changed is left out, and a retry is always named."""
from pathlib import Path
from unittest.mock import Mock, patch
from contextlib import redirect_stdout
import hashlib
import io
import json
import os
import re
import runpy
import tempfile
import threading
import time

ROOT = Path(__file__).resolve().parents[1]
matrix = runpy.run_path(str(ROOT/'scripts/dev/matrix.py'))
renewal = runpy.run_path(str(ROOT/'scripts/dev/renewal.py'))
review = runpy.run_path(str(ROOT/'scripts/dev/review.py'))
work_tool = runpy.run_path(str(ROOT/'scripts/dev/work.py'))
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


# Offline Composer can refresh the access time even when data and mtime stay identical.
# This must still invalidate the inventory if it happens on the shared source.
with tempfile.TemporaryDirectory() as work:
    project = Path(work).resolve()
    files = project/'files'
    files.mkdir()
    archive = files/'package.zip'
    archive.write_bytes(b'package')
    def touch_access(path):
        stat = path.stat()
        time.sleep(.01)
        os.utime(path, ns=(stat.st_atime_ns + 1_000_000,stat.st_mtime_ns))
    initial = matrix['inventory']([files])
    touch_access(archive)
    before = matrix['inventory']([files])
    assert before != initial

    def composer_config(cmd, **kwargs):
        assert cmd[-3:] == ['config','cache-files-dir','--absolute']
        assert kwargs['env']['COMPOSER_DISABLE_NETWORK'] == '1'
        return str(Path(kwargs['env'].get('COMPOSER_CACHE_DIR',project))/'files')

    copies = []
    def install(cmd, **kwargs):
        assert cmd[:2] == ['composer','install'] and '--no-scripts' in cmd and '--no-plugins' in cmd
        assert kwargs['env']['COMPOSER_DISABLE_NETWORK'] == '1' and kwargs['check']
        assert kwargs['timeout'] == (None if not copies else 60)
        target = Path(kwargs['env']['COMPOSER_CACHE_DIR'])/'files/package.zip'
        copies.append(target)
        assert target.read_bytes() == archive.read_bytes() and not target.samefile(archive)
        touch_access(target)

    with patch('subprocess.check_output', side_effect=composer_config), patch('subprocess.run',install):
        renewal['install_packages'](project,{})
        renewal['install_packages'](project,{},timeout=60)
        assert len(copies)==2 and not any(p.exists() for p in copies) and before==matrix['inventory']([files])
        with patch('subprocess.check_output',return_value=str(files)):
            try:
                renewal['install_packages'](project,{})
                raise AssertionError('Composer ignored the scratch location')
            except ValueError:
                pass
        (files/'redirect.zip').symlink_to(archive)
        try:
            renewal['install_packages'](project,{})
            raise AssertionError('Linked package could update shared input')
        except ValueError:
            pass
        assert len(copies)==2


def choice(mode, files=('src/Application/Message.php',), proof=proof, current=same, ancestor=0):
    done = type('Done', (), dict(returncode=ancestor))
    with patch.dict(glob, changed=lambda _: list(files),git=lambda *args: 'f'*40), patch('subprocess.run', return_value=done):
        return set(matrix['choose'](mode, 'b'*40, proof, current, dict.fromkeys(files, True))[0])


application = SHARES | {'endurance'}
everything = application | {'restore', 'console'}
assert choice('release') == application and choice('release', ['scripts/dev/console.py']) == application | {'console'}
assert choice('release', ['web/app.js', 'src/Http/Web.php', 'docs/link.md']) == application
assert choice('release',proof=dict(proof,revision='f'*40)) == application | CLIENTS
for name in ['tests/reconnect.py','tests/capture.cjs', 'tests/terminal.php', 'tests/terminal.py', 'tests/channel.php', 'tests/test_channel.py',
             'tests/peers.cjs', 'src/Infrastructure/AgentDialogues.php']:
    assert choice('release', [name]) == application | CLIENTS, name
for reason in (dict(files=['src/Link/TmuxPrompt.php']), dict(files=['src/Infrastructure/HostLink.php']), dict(files=['scripts/dev/driver.py']), dict(proof=None),
               dict(current=dict(claude='3', codex='2')), dict(current=dict(claude=None, codex='2')), dict(ancestor=1)):
    assert choice('release', **reason) == application | CLIENTS, reason
assert choice('stable') == everything and choice('stable', ['src/Link/ClientTurn.php']) == everything | CLIENTS
documents = ['README.md', 'docs/spec/current/README.md', 'scripts/dev/README.md', 'notes/handover/current.md']
for mode in ('work', 'release'):
    assert not choice(mode, documents, proof=None)
    assert choice(mode, documents+['scripts/dev/work.py'], proof=None) == {'tooling'}
    phone = ['tests/access/phone.cjs']
    assert choice(mode, phone, proof=None) == {'browser-phone'}
    assert choice(mode, phone+['scripts/dev/checks.sh'], proof=None) == {'browser-phone','tooling'}
    assert 'terminal' in choice(mode, phone+['src/Link/ClientTurn.php'], proof=None)
    assert choice(mode, documents+['web/layout.css'], proof=None) == {'archive-web1','archive-web2','archive-web3','archive-phone'}
assert choice('stable', documents, proof=None) == everything | CLIENTS
for path in ('AGENTS.md', 'CLAUDE.md', 'docs/agent.md', 'docs/governance/v1.md', '.rules.md',
             'docs/.nested/README.md', 'docs/.private.md', 'docs/read\nme.md', '.github/workflows/test.yml',
             'web/.config', 'unknown.md', 'docs/README.html'):
    assert choice('release', documents+[path]) == everything | CLIENTS, path
assert choice('release', []) == everything | CLIENTS
assert choice('release', documents+['scripts/dev/work.py', 'src/Link/TmuxPrompt.php']) == application | CLIENTS
assert choice('release', ['web/layout.css', 'tests/test_work.py']) == {
    'tooling', 'archive-web1', 'archive-web2', 'archive-web3', 'archive-phone'}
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

calls.clear()
with patch.dict(glob, run=fake):
    assert matrix['execute'](['good','shaky'], {}, 'd'*40, retry=False) == (['shaky'], [])
    assert sorted(calls) == ['good','shaky']

fixtures = runpy.run_path(str(ROOT/'scripts/dev/fixtures.py'))
copy = fixtures['materialize']
with tempfile.TemporaryDirectory(prefix='sohub-archive-', dir='/tmp') as tmp:
    pool = Path(tmp)
    (pool/('f'*40)).mkdir()
    try:
        copy(pool, 'f'*40, pool/'tampered')
        raise AssertionError('Accepted prefilled tree')
    except ValueError:
        assert not (pool/'tampered').exists()
    def prepare(directory, revision):
        (directory/'probe').write_text(revision)
    with patch.dict(copy.__globals__, build=Mock(side_effect=prepare)) as tools:
        copy(pool, 'a'*40, pool/'one')
        (pool/'one/probe').write_text('private')
        copy(pool, 'a'*40, pool/'two')
        assert (pool/'two/probe').read_text() == 'a'*40
        assert tools['build'].call_count == 1

        def initialize(destination):
            (destination/'PG_VERSION').write_text('test')

        with patch.dict(copy.__globals__, init_database=Mock(side_effect=initialize)) as inputs:
            for n in ('alpha', 'beta'):
                pg = pool/n
                copy(pool, 'a'*40, pg, database=True)
                assert (pg/'PG_VERSION').read_text() == 'test'
                assert not (pg/'postmaster.pid').exists()
                (pg/'PG_VERSION').write_text(n)
                (pg/'postmaster.pid').touch()
            assert inputs['init_database'].call_count == 1
            (pool/('database-'+'a'*40)/'postmaster.pid').touch()
            for revision in ('a'*40, 'b'*40):
                try:
                    copy(pool, revision, pool/'untrusted', database=True)
                    raise AssertionError('Accepted active or unrelated database')
                except ValueError:
                    assert not (pool/'untrusted').exists()

        for revision in ('b'*40, '../other'):
            try:
                copy(pool, revision, pool/'three')
                raise AssertionError('Accepted unrelated revision')
            except (FileExistsError, ValueError):
                assert not (pool/'three').exists()
    with tempfile.TemporaryDirectory(prefix='sohub-archive-', dir='/tmp') as bad:
        with patch.dict(copy.__globals__, build=Mock(side_effect=RuntimeError)) as tools:
            for problem in (RuntimeError,FileExistsError):
                try:
                    copy(Path(bad), 'a'*40, pool/'absent')
                    raise AssertionError('Expected failure')
                except problem:
                    assert not (pool/'absent').exists() and tools['build'].call_count == 1

# Each terminal suite already launches its own group of clients.
pools = Mock(wraps=glob['ThreadPoolExecutor'])
with patch.dict(glob, run=lambda name,*_: calls.append(name) or True, ThreadPoolExecutor=pools):
    for jobs in (['codex','claude','archive-web1'], ['archive-web1','archive-web2']):
        pools.reset_mock()
        calls.clear()
        assert matrix['execute'](jobs, {}, 'd'*40) == ([],[])
        pools.assert_called_once_with(2)
        assert sorted(calls) == sorted(jobs)
        if 'codex' in jobs:
            assert calls == ['codex','claude','archive-web1']

calls.clear()
with patch.dict(glob, run=fake):
    assert matrix['execute'](['good','terminal'], {}, 'e'*40) == (['terminal'], [])
    assert calls == ['terminal','good','terminal']

# Reduce the next wave during contention without losing a suite or blocking the last worker.
with tempfile.TemporaryDirectory() as work:
    pressure = Path(work)
    assert matrix['capacity'](pressure) == 2
    for resource,kind,threshold in [('cpu','some',50),('memory','full',5),('io','full',20)]:
        sensor = pressure/resource
        sensor.write_text(f'{kind} avg10={threshold-1}.99 avg60=0.00 total=1\n')
        assert matrix['capacity'](pressure) == 2
        sensor.write_text(f'{kind} avg10={threshold}.00 avg60=0.00 total=2\n')
        assert matrix['capacity'](pressure) == 1
        sensor.write_text('unknown\n')
        assert matrix['capacity'](pressure) == 2
    finished = threading.Event()
    together = threading.Barrier(2,timeout=5)
    def bounded(name,*args):
        if name == 'start':
            time.sleep(.02)
            finished.set()
        else:
            assert finished.is_set()
            together.wait()
        return True
    with patch.dict(glob, run=bounded, capacity=Mock(side_effect=[1,2])):
        assert matrix['execute'](['start','middle','last'], {}, 'e'*40) == ([],[])

# A runner that stops before writing its record proves nothing, even beside an older success.
with tempfile.TemporaryDirectory() as work:
    folder, head = Path(work), 'd'*40
    old = folder/f'{head[:10]}-restore-old.log'
    old.write_text(f'Start {head} restore\nEnd restore 3s exit 0\n')
    def silent(*args, **kwargs):
        return type('Done', (), dict(returncode=0))
    def written(revision, code=0):
        def act(*args, **kwargs):
            log = folder/f'{head[:10]}-restore-{revision[:3]}{code}.log'
            log.write_text(f'Start {revision} restore\nEnd restore 3s exit {code}\n')
            return type('Done', (), dict(returncode=code, stdout=f'Run {log.stem}\n'.encode()))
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

# A failed release still has twelve independently verified successes. Keep those
# durations visible and run the thirteenth again under the normal authority gate.
with tempfile.TemporaryDirectory() as work:
    project = Path(work).resolve()
    folder = project/'local/checks'
    folder.mkdir(parents=True)
    primary = project/'primary/checks'
    primary.mkdir(parents=True)
    active = project/'local/supervisor/active.json'
    active.parent.mkdir()
    active.write_text('{"approval":"GO"}')
    active.chmod(0o600)
    dependency = project/'composer.lock'
    dependency.write_text('version one')
    # Exercise the runtime adapter offline, including a nested Playwright installation.
    playwright = project/'playwright'
    (playwright/'node_modules/playwright-core').mkdir(parents=True)
    binary = playwright/'cli.js'
    binary.write_text('fixture')
    env = dict(PATH='/tools', HOME=str(project), PLAYWRIGHT_BROWSERS_PATH=str(project/'browsers'))
    with patch('subprocess.check_output', return_value=b'PATH=/tools\0FLAGS=a=b\0'):
        assert matrix['runtime'](env) == dict(PATH='/tools', FLAGS='a=b')
    with patch('shutil.which', return_value=str(binary)), \
            patch('subprocess.check_output', return_value=str(project/'packages')) as composer:
        paths = matrix['dependencies'](env)
        assert {playwright, project/'browsers', project/'packages'} <= set(paths)
        assert project/'playwright-core' not in paths
        assert composer.call_args.kwargs['env']['COMPOSER_DISABLE_NETWORK'] == '1'
    initial = matrix['inventory']([playwright])
    assert initial == matrix['inventory']([playwright])
    dangling = playwright/'manual'
    dangling.symlink_to('optional-file')
    absent = matrix['inventory']([playwright])
    assert initial != absent
    (playwright/'optional-file').write_text('now installed')
    assert absent != matrix['inventory']([playwright])
    binary.write_text('changed')
    assert initial != matrix['inventory']([playwright])
    head = 'f'*40
    names = [*matrix['SHARES'], 'endurance', *matrix['CLIENTS'], 'restore']
    assert len(names) == 13
    state = dict(failing=True, authorized=0)
    executed = []
    def runner(command, **kwargs):
        if command[-2:] == ['--hook', 'verify']:
            state['authorized'] += 1
            assert kwargs['check']
            return
        assert command[:2] == ['bash', 'scripts/dev/checks.sh']
        assert 'CODEX_TOOL_CALL_ID' not in kwargs['env']
        name = command[2]
        executed.append(name)
        code = int(name == 'restore' and bool(state['failing']))
        if state['failing'] == 'once':
            state['failing'] = False
        time.sleep(0.01)  # Make the order of the private attempt and the new log unambiguous.
        with tempfile.NamedTemporaryFile(dir=folder, prefix=head[:10]+'-'+name+'-', suffix='.log', delete=False) as out:
            out.write(f'Start {head} {name}\nEnd {name} 7s exit {code}\n'.encode())
        return Mock(returncode=code, stdout=f'approved\nRun {Path(out.name).stem}\n'.encode())

    def exercise(mode='release', selected=names):
        trace = io.StringIO()
        with redirect_stdout(trace):
            print(len(selected), 'suites · fixture ·', *selected)
            code = matrix['verify'](mode, selected, same, head, {folder,primary})
        return work_tool['summary'](trace.getvalue(), code), trace.getvalue()

    with patch.dict(glob, ROOT=project, CHECKS=folder, PROOF=folder/'clients.json',
                    git=lambda *a: head if a[0]=='rev-parse' else '', versions=lambda: same,
                    runtime=lambda env: dict(PATH='test'), dependencies=lambda env: [dependency]), \
            patch('subprocess.run', runner):
        with patch.dict('os.environ',CODEX_TOOL_CALL_ID='initial'):
            result, _ = exercise()
        assert result['failed'] == ['restore'] and executed.count('restore') == 2
        assert result['proofs'] == 12 and result['inputs'] == 'stable'
        assert (result['attempts'],result['suite_seconds'],result['retained_seconds']) == (14,98,0)
        assert len(list(folder.glob('*.proof'))) == 12 and not (folder/'clients.json').exists()
        executed.clear()
        state['failing'] = False
        with patch.dict('os.environ',CODEX_TOOL_CALL_ID='next'):
            result, trace = exercise()
        assert executed == ['restore'] and state['authorized'] == 2
        assert (result['attempts'],result['suite_seconds'],result['retained_seconds']) == (1,7,84)
        assert result['proofs'] == 1 and result['inputs'] == 'stable'
        assert len(result['reused']) == 12 and result['checks'] == dict.fromkeys(names,7)
        assert result['failed'] == result['retried'] == []
        receipt = dict(result, revision=head, mode='release')
        log = folder/'sample.json'
        log.write_text(json.dumps(receipt))
        digest = hashlib.sha256(log.read_bytes()).hexdigest()
        record = dict(review=dict(matrix='checks/sample.json', matrix_digest=digest, checks=result['checks']))
        glob['EVIDENCE']['matrix_receipt'](active.parent, record, head)
        for bad in (trace.replace('Reused ', 'Reused unknown '),
                    trace.replace('archive-core=', 'foreign='), trace.replace('archive-core=', 'endurance=')):
            assert work_tool['summary'](bad, 0) is None
        # A completely covered run still has to verify its authority.
        with patch('subprocess.run', side_effect=PermissionError) as refused:
            try:
                exercise()
                raise AssertionError('Authority was bypassed')
            except PermissionError:
                assert refused.call_args.args[0][-2:] == ['--hook', 'verify']
        assert 'reused' not in exercise('work', ['endurance'])[0]
        assert 'reused' not in exercise('stable', ['restore'])[0]
        state['failing'] = 'once'
        assert exercise(selected=['restore'])[0]['retried'] == ['restore']
        assert 'reused' not in exercise(selected=['restore'])[0]
        assert exercise(selected=['restore'])[0]['reused'].keys() == {'restore'}
        # A previous same-revision client receipt must not make a later
        # terminal failure disappear, in either checkout.
        for directory in (primary,folder):
            time.sleep(0.01)
            (directory/f'{head[:10]}-terminal-failed.log').write_text(f'Start {head} terminal\nEnd terminal 1s exit 1\n')
            executed.clear()
            with patch.dict(glob, changed=lambda _: []), patch('subprocess.run',return_value=Mock(returncode=0)):
                selected,_ = matrix['choose']('release',None,json.loads((folder/'clients.json').read_text()),
                                              same, {'src/Http/Web.php':True})
            assert CLIENTS <= set(selected)
            outcome,_ = exercise(selected=selected)
            assert 'terminal' in executed and 'terminal' not in outcome.get('reused',{})
        # Simulate a later failure in the other checkout before the next release.
        time.sleep(0.01)
        (primary/f'{head[:10]}-restore-failed.log').write_text(f'Start {head} restore\nEnd restore 1s exit 1\n')
        assert 'reused' not in exercise(selected=['restore'])[0]
        # A changed context during a run with reuse cannot yield a new release receipt.
        with patch.dict(glob, versions=lambda: dict(same, codex='new')):
            try:
                exercise(selected=['terminal'])
                raise AssertionError('Changed tool version during reuse')
            except SystemExit as error:
                assert 'inputs changed' in str(error)
        identity = matrix['release_context']
        context = identity(head, {}, same)
        assert context and context != identity('b'*40, {}, same)
        assert context != identity(head, {'CHANGED':'1'}, same)
        assert context != identity(head, {}, dict(same, codex='3'))
        assert identity(head, {}, dict(same, claude=None)) is None
        with patch.dict(glob, runtime=lambda _: dict(PATH='changed')):
            assert context != identity(head, {}, same)
        dependency.write_text('version two')
        assert context != identity(head, {}, same)
        assert 'reused' not in exercise(selected=['terminal'])[0]
        with patch.dict(glob, dependencies=lambda _: [project/'missing']):
            assert identity(head, {}, same) is None
            unavailable = exercise(selected=['terminal'])[0]
            assert 'reused' not in unavailable and unavailable['proofs'] == 0 and unavailable['inputs'] == 'unavailable'
        with patch.dict(glob, versions=lambda: dict(same, codex='new')):
            drift = exercise(selected=['terminal'])[0]
            assert 'reused' not in drift and drift['proofs'] == 0 and drift['inputs'] == 'changed'
        assert 'reused' not in exercise(selected=['terminal'])[0]
        dependency.write_text('interrupt')
        with patch.dict(glob,remember=lambda *args: 0):
            assert exercise(selected=['terminal'])[0]['proofs'] == 0
        executed.clear()
        resumed = exercise(selected=['terminal'])[0]
        assert not executed and 'terminal' in resumed['reused']
        dependency.write_text('different')
        assert 'reused' not in exercise(selected=['terminal'])[0]

print('13 selected at 7 s each: fresh 91 suite-seconds, 1 rerun 7, retained 84. First failure and retry cost 98.')

print('Suite choice, complete shares, named retries and release resumption passed.')
