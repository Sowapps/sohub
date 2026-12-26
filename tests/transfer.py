#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Disposable fixtures only. No real supervision record, client or remote is used."""
import fcntl
import json
import os
from pathlib import Path
import runpy
import subprocess as sp
import sys
import tempfile
import uuid

SOURCE = Path(__file__).resolve().parents[1]
TOOL = runpy.run_path(str(SOURCE/'scripts/dev/transfer.py'))


def state(root):
    """Every file with its content, mode and time, Git internals included."""
    return {str(p): (p.read_bytes(), p.stat().st_mode, p.stat().st_mtime_ns)
            for p in root.rglob('*') if p.is_file()}


def inspect(prepare=None, old='codex', new='claude'):
    with tempfile.TemporaryDirectory() as work:
        root, directory, request = TOOL['sandbox'](work, old, new)
        if prepare:
            prepare(root, directory, request)
        before = state(root)
        result = TOOL['preflight'](root, directory, request)
        assert state(root) == before, 'The preflight wrote something'
        return result


def record(**change):
    def apply(root, directory, request):
        path = directory/'AF.closed.json'
        TOOL['write'](path, {**json.loads(path.read_text()), **change})
    return apply


def ask(**change):
    return lambda root, directory, request: request.update(change)


# Both directions pass on consistent fixtures.
for pair in (('codex', 'claude'), ('claude', 'codex')):
    assert inspect(old=pair[0], new=pair[1]) == ([], []), pair

refused = [
    ask(project='sohub'), ask(owner=str(uuid.uuid4())), ask(session_name='ADP SoHub Codex'),
    ask(session_name='ADP SoHubClaude'), ask(revision='a'*40), ask(revision='HEAD'), ask(plan='../AF'),
    ask(to='codex'), ask(quota_to=100), ask(quota_from=101),
    record(approval='NO'), record(evidence=' '), record(verified='a'*40), record(review={}),
    record(readiness=''), record(targetThread=str(uuid.uuid4())), record(transferTo='codex'),
    record(scope=['verify']),
    lambda root, directory, request: (root/'untracked').write_text('keep'),
    lambda root, directory, request: (root/'notes/handover/AF.md').write_text('changed'),
    lambda root, directory, request: (root/'local/docs/suivi.md').write_text('Unrelated entry'),
    lambda root, directory, request: (root/'local/docs/suivi.md').chmod(0o644),
    lambda root, directory, request: (directory/'holder').chmod(0o644),
    lambda root, directory, request: TOOL['write'](directory/'active.json', {}),
    lambda root, directory, request: TOOL['write'](directory/'AG.pending.json', {}),
    lambda root, directory, request: TOOL['write'](directory/'AF.transferred', 'done'),
    lambda root, directory, request: (directory/'AF.closed.json').unlink(),
    lambda root, directory, request: (directory/'AF.files/manifest.json').unlink(),
]
for number, change in enumerate(refused):
    assert inspect(change)[0], 'Accepted counterexample %d' % number

# Depletion of the outgoing client warns without blocking the check.
problems, warnings = inspect(ask(quota_from=100))
assert not problems and 'Source quota' in warnings[0]
problems, warnings = inspect(ask(quota_from=None, quota_to=95))
assert not problems and len(warnings) == 2

# A role change in progress is noticed, and its lock is left alone.
with tempfile.TemporaryDirectory() as work:
    root, directory, request = TOOL['sandbox'](work)
    with (directory/'handover.lock').open('w') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        assert TOOL['preflight'](root, directory, request)[0] == ['Another role change holds the handover lock.']

expected = {'ok': 'rehearsed', 'quota-low': 'rehearsed', 'no-answer': 'rolled-back', 'wrong-answer': 'rolled-back'}
for scenario in TOOL['SCENARIOS']:
    outcome, problems, warnings = TOOL['simulate'](scenario)
    assert outcome == expected.get(scenario, 'blocked'), (scenario, outcome, problems)
    assert bool(problems) == (outcome != 'rehearsed'), scenario
assert TOOL['simulate']('duplicate')[1] == ['Duplicate message.']
assert TOOL['simulate']('concurrent')[1] == ['Concurrent message.']

# The command itself, from a copy inside a disposable primary checkout.
with tempfile.TemporaryDirectory() as work:
    copies = {'scripts/dev/'+name: (SOURCE/'scripts/dev'/name).read_text() for name in ('transfer.py', 'adp.py')}
    root, directory, request = TOOL['sandbox'](work, extra=copies)

    def run(*args):
        return sp.run([sys.executable, '-IB', str(root/'scripts/dev/transfer.py'), *args], cwd=root,
                      env=TOOL['environment'](), capture_output=True, text=True, timeout=60)

    options = [item for key, value in request.items() for item in ('--'+key.replace('_', '-'), str(value))]
    before = state(root)
    call = run('--check', *options)
    assert call.returncode == 0 and 'Result: consistent' in call.stdout, (call.stdout, call.stderr)
    assert request['owner'] not in call.stdout
    assert run('--check').returncode == 2
    assert run('--simulate', '--project', 'SoHub').returncode == 2
    assert run('--che', *options).returncode == 2
    call = run('--simulate')
    assert call.returncode == 0 and 'authorizes no transfer' in call.stdout, (call.stdout, call.stderr)
    assert state(root) == before

print('Dry-run handover: both directions, refusals, quota, messages, rollback and read-only checks passed.')
