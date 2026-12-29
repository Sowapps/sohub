#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Run the acceptance suites of the committed revision, as many at once as this host bears.

  matrix.py work [SINCE]   only what the changes since SINCE touch. For the work in progress, never enough to deliver
  matrix.py release        the whole application. The launcher and the backup drill when they changed. The real clients run only
                           when the relay, the way a session connects or a client version changed
  matrix.py stable         the same with the long endurance, before a stable version
  matrix.py plan MODE      print the choice and its reasons without running anything

The model behind the real clients is simulated on this host. No provider quota is used.
A failed suite runs once more, alone. The summary names it, so that an unstable case is never hidden.
"""
from concurrent.futures import ThreadPoolExecutor
from contextlib import contextmanager, nullcontext
import fcntl
import json
import os
from pathlib import Path
import re
import runpy
import subprocess as sp
import sys
import time

ROOT = Path(__file__).resolve().parents[2]
CHECKS = ROOT/'local/checks'
PROOF = CHECKS/'clients.json'
SHARES = runpy.run_path(str(ROOT/'scripts/dev/review.py'))['SHARES']
OTHERS = ('restore', 'console')
CLIENTS = ('codex', 'claude', 'terminal', 'outage')
# Seconds measured on 25 December 2026. Only the order depends on them.
COST = {'codex': 145, 'claude': 110, 'terminal': 78, 'outage': 68, 'endurance': 50, 'console': 26, 'restore': 4, 'archive-core': 22,
        'archive-access1': 70, 'archive-access2': 70, 'archive-phone': 41, 'archive-web1': 75, 'archive-web2': 75, 'archive-web3': 75}
# What the real clients exercise. Anything here makes them run again.
# Operator decision, 25 December 2026: real clients run when they are the subject, never as a routine.
RELAY = re.compile(r'src/Link/|src/Infrastructure/(HostLink|SessionAccess|LocalEnrollment|AgentDialogues)\.php|scripts/(link|offer|snapshot|publish|reopen)\.'
                   r'|tests/(bridge|capture|peer|terminal|channel|test_channel)|scripts/remote/|scripts/dev/(driver|renewal|queued|agent|sohub-mcp|channel|channel-peer)\.py')
TOUCHES = ((re.compile(r'tests/(access|account|run|Fixture)[^/]*\.php|tests/(account|http)/|composer\.|public/'), SHARES),
           (re.compile(r'web/|tests/access/.*\.cjs|src/Http/'), ('archive-web1', 'archive-web2', 'archive-web3', 'archive-phone')),
           (re.compile(r'src/(Infrastructure|Application|Http|Protocol|Identity)/|database/|tests/access/.*\.php'), ('archive-access1', 'archive-access2', 'archive-core')),
           (re.compile(r'src/Link/|scripts/|tests/[^/]+\.(php|py)$|docs/'), ('archive-core',)),
           (re.compile(r'scripts/dev/(adp|console|claude)|tests/console'), ('console',)),
           (re.compile(r'scripts/dev/(backup|forge|release)|database/'), ('restore',)))


def git(*args):
    return sp.check_output(['git', *args], cwd=ROOT, text=True).strip()


def versions():
    found = {}
    for name in ('claude', 'codex'):
        try:
            found[name] = sp.run([name, '--version'], capture_output=True, text=True, timeout=20, check=True).stdout.strip()
        except (OSError, sp.SubprocessError):
            found[name] = None
    return found


def changed(since):
    return git('diff', '--name-only', since, 'HEAD').splitlines()


def clients_due(proof, current):
    """Why the real clients must run again, or None when their last success still covers this revision."""
    if not proof or not all(current.values()):
        return 'no recorded success'
    if proof.get('versions') != current:
        return 'client version changed'
    if sp.run(['git', 'merge-base', '--is-ancestor', proof['revision'], 'HEAD'], cwd=ROOT, stderr=sp.DEVNULL).returncode:
        return 'recorded on another branch'
    touched = [name for name in changed(proof['revision']) if RELAY.match(name)]
    return 'changed '+touched[0] if touched else None


def choose(mode, since, proof, current):
    due = clients_due(proof, current)
    if mode == 'work':
        files = changed(since)
        picked = {suite for pattern, suites in TOUCHES if any(pattern.match(name) for name in files) for suite in suites}
        if any(re.match(r'src/Link/|scripts/link\.php|tests/(terminal|editor|tmux)', name) for name in files):
            picked.add('terminal')
        return sorted(picked, key=lambda name: -COST[name]), 'changes since '+since[:10]
    # The launcher and the backup drill concern few changes. A stable version checks them once more.
    files = changed('origin/main')
    needed = {suite for pattern, group in TOUCHES if any(pattern.match(name) for name in files) for suite in group}
    suites = [*SHARES, 'endurance', *(name for name in OTHERS if mode == 'stable' or name in needed)]
    if due:
        suites += CLIENTS
    return sorted(suites, key=lambda name: -COST[name]), due or 'real clients still covered by '+proof['revision'][:10]


def run(suite, env, head):
    """Only the record written by this very run counts, for the revision chosen at the start."""
    former = set(CHECKS.glob(f'*-{suite}-*.log'))
    code = sp.run(['bash', 'scripts/dev/checks.sh', suite], cwd=ROOT, env=env, stdin=sp.DEVNULL, stdout=sp.DEVNULL, stderr=sp.DEVNULL).returncode
    logs = [path for path in CHECKS.glob(f'{head[:10]}-{suite}-*.log') if path not in former]
    lines = logs[0].read_text(errors='replace').splitlines() if len(logs) == 1 else []
    end = lines[-1] if lines and lines[0] == f'Start {head} {suite}' else f'End {suite} without a record for this revision'
    print(time.strftime('%H:%M:%S'), end, flush=True)
    return code == 0 and end.endswith(' exit 0')


def execute(suites, env, head):
    # Each terminal suite already runs multiple clients and browsers. Overlapping
    # them on the shared host delays input and can exhaust the local admission window.
    # Terminal already runs five independent sessions. Reserve the host lane
    # until their teardown completes, including when there are no other clients.
    failed = []
    if 'terminal' in suites and not run('terminal', env, head):
        failed.append('terminal')
    slow = [name for name in suites if name in CLIENTS and name != 'terminal']
    quick = [name for name in suites if name not in CLIENTS]
    with ThreadPoolExecutor(1) as real, ThreadPoolExecutor(1 if slow else 2) as app:
        jobs = {name: (real if name in CLIENTS else app).submit(run, name, env, head) for name in [*slow, *quick]}
        failed.extend(name for name, job in jobs.items() if not job.result())
    unstable = [name for name in failed if run(name, env, head)]
    return [name for name in failed if name not in unstable], unstable


@contextmanager
def exclusive_release(root):
    """Share one advisory lock between the supervisor and its isolated checkouts."""
    directory = os.open(root, os.O_RDONLY | os.O_DIRECTORY)
    try:
        try:
            fcntl.flock(directory, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            raise SystemExit('A full acceptance run is already active. Wait for its result.')
        yield
    finally:
        os.close(directory)


def main(args):
    dry = args[:1] == ['plan']
    args = args[1:] if dry else args
    if not args or args[0] not in ('work', 'release', 'stable') or len(args) > (2 if args[0] == 'work' else 1):
        raise SystemExit(__doc__)
    if git('status', '--porcelain'):
        raise SystemExit('Commit first. Only a committed revision can be tested.')
    since = git('rev-parse', args[1] if len(args) == 2 else 'origin/main') if args[0] == 'work' else ''
    proof = json.loads(PROOF.read_text()) if PROOF.is_file() else None
    current = versions()
    suites, reason = choose(args[0], since, proof, current)
    print(len(suites), 'suites ·', reason, '·', ' '.join(suites), flush=True)
    if dry or not suites:
        return 0
    lock = nullcontext()
    if args[0] != 'work':
        source = sp.run(['git','config','--local','--get','sohub.supervisorRoot'], cwd=ROOT, capture_output=True, text=True)
        if source.returncode not in (0, 1):
            raise SystemExit('Cannot locate the supervisor checkout.')
        lock = exclusive_release(source.stdout.strip() or ROOT)
    with lock:
        return verify(args[0], suites, current)


def verify(mode, suites, current):
    head = git('rev-parse', 'HEAD')
    env = dict(os.environ, SOHUB_ENDURANCE='180' if mode == 'stable' else '20')
    began = time.time()
    failed, unstable = execute(suites, env, head)
    if git('rev-parse', 'HEAD') != head:
        raise SystemExit('The revision changed during the run. Nothing is proven.')
    if set(CLIENTS) <= set(suites) and not set(CLIENTS) & set(failed):
        PROOF.write_text(json.dumps(dict(revision=head, versions=current)))
    print('Finished in %d s · failed %s · passed only alone %s' % (time.time()-began, ' '.join(failed) or 'none', ' '.join(unstable) or 'none'))
    return 1 if failed else 0


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))
