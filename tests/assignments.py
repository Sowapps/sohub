# @author Florent HAZARD <f.hazard@sowapps.com>
"""Exercise assignment liveness checks with private disposable records."""
import importlib.util
import json
import os
import stat
import tempfile
from pathlib import Path

source = Path(__file__).resolve().parents[1] / 'scripts/dev/claude.py'
spec = importlib.util.spec_from_file_location('claude_runner', source)
claude = importlib.util.module_from_spec(spec)
spec.loader.exec_module(claude)

# The command name may hold spaces and parentheses.
rest = ' '.join(['S'] + ['0'] * 18 + ['4242'] + ['0'] * 5)
assert claude.parse_start('12 (a) b (c) ' + rest) == 4242
assert claude.parse_start('12 (x) ' + rest.replace('S', 'Z', 1)) is None
assert claude.parse_start('12 (x) S 1 2') is None
assert claude.parse_start('') is None
assert claude.parse_start('12 (x) ' + rest.replace('4242', 'abc')) is None

# The real identity of this process is readable and stable.
assert isinstance(claude.identity(os.getpid()), int)
assert claude.identity(os.getpid()) == claude.identity(os.getpid())
assert claude.identity(0) is None and claude.identity('1') is None

with tempfile.TemporaryDirectory() as work:
    root = Path(work)
    os.chmod(root, 0o700)

    def job(name, status=None, runner=None):
        path = root / name
        path.mkdir()
        if status is not None:
            (path / 'status.json').write_text(status if isinstance(status, str) else json.dumps(status))
        if runner is not None:
            (path / 'runner.json').write_text(runner if isinstance(runner, str) else json.dumps(runner))
        return path

    namespace = claude.process_namespace()
    live = {os.getpid(): 1000, 2: 2000}
    original = claude.identity
    claude.identity = lambda pid: live.get(pid)
    try:
        running = dict(state='running', revision='x')
        state = claude.assignment_state
        assert state(job('alive', running, dict(pid=os.getpid(), start=1000,namespace=namespace))) == 'running'
        assert state(job('sandbox', running, dict(pid=os.getpid(), start=1000, namespace='different'))) == 'unverified'
        # PID reused by another process: same PID, different start time.
        assert state(job('reused', running, dict(pid=os.getpid(), start=999,namespace=namespace))) == 'stale'
        # Process gone.
        assert state(job('gone', running, dict(pid=77777, start=5,namespace=namespace))) == 'stale'
        # Legacy record without identity file.
        assert state(job('legacy', running)) == 'incomplete'
        # Corrupt or malformed identity.
        assert state(job('corrupt', running, '{oops')) == 'incomplete'
        assert state(job('partial', running, dict(pid=os.getpid()))) == 'incomplete'
        assert state(job('types', running, dict(pid='1', start=1000))) == 'incomplete'
        assert state(job('negative', running, dict(pid=-1, start=1))) == 'incomplete'
        assert state(job('boolean', running, dict(pid=True, start=True))) == 'incomplete'
        # Missing or corrupt status.
        assert state(job('nostatus')) == 'incomplete'
        assert state(job('badstatus', '{"state": "run')) == 'incomplete'
        assert state(job('emptystatus', '')) == 'incomplete'
        assert state(job('nostate', dict(revision='x'))) == 'incomplete'
        assert state(job('liststatus', '[]')) == 'incomplete'
        assert state(root / 'absent') == 'incomplete'
        # Finished records ignore the identity, with or without it.
        assert state(job('done', dict(state='review', seconds=3), dict(pid=77777, start=5))) == 'review'
        assert state(job('interrupted', dict(state='interrupted'))) == 'interrupted'
        # The checks never touch the records.
        before = (root / 'gone' / 'status.json').read_text()
        state(root / 'gone')
        assert (root / 'gone' / 'status.json').read_text() == before
    finally:
        claude.identity = original

    # Atomic private writes replace whole content and leave no temporary file.
    target = root / 'atomic' / 'status.json'
    target.parent.mkdir()
    claude.write_atomic(target, 'first\n')
    claude.write_atomic(target, 'second\n')
    assert target.read_text() == 'second\n'
    assert stat.S_IMODE(target.stat().st_mode) == 0o600
    assert [p.name for p in target.parent.iterdir()] == ['status.json']
    # A failed write keeps the previous content and removes its temporary file.
    try:
        claude.write_atomic(target, b'bytes')
        raise SystemExit('write should fail')
    except TypeError:
        pass
    assert target.read_text() == 'second\n'
    assert [p.name for p in target.parent.iterdir()] == ['status.json']

    # The runner record describes this process and is private.
    own = root / 'own'
    own.mkdir()
    assert claude.record_runner(own)
    record = json.loads((own / 'runner.json').read_text())
    assert record == dict(pid=os.getpid(), start=claude.identity(os.getpid()), namespace=namespace)
    assert stat.S_IMODE((own / 'runner.json').stat().st_mode) == 0o600
    claude.write_atomic(own / 'status.json', json.dumps(dict(state='running')))
    assert claude.assignment_state(own) == 'running'
    # A record from a different start time of the same PID is stale with the real lookup.
    record['start'] += 1
    (own / 'runner.json').write_text(json.dumps(record))
    assert claude.assignment_state(own) == 'stale'

print('assignments ok')
