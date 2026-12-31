#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""One elapsed acceptance allowance per approved development, shared by its checkouts."""
import argparse
from contextlib import contextmanager
import fcntl
import json
import os
from pathlib import Path
import re
import runpy
import signal
import subprocess as sp
import sys
import tempfile
import time
import uuid

DEV = Path(__file__).resolve().parent


def notice(message):
    print('Acceptance:', message, file=sys.stderr, flush=True)


def allowance(state, now):
    # Overlapping groups use the same deadline. Charge the union of their intervals.
    used = state['spent']
    if state['running']:
        if now < state['since']:
            raise ValueError('Interrupted clock. Reconcile the previous run.')
        used += now - state['since']
    return state['development'] - used


def projected(state, name, estimate):
    prior = [row['seconds'] for row in state['runs'] if row['group'] == name]
    return max(estimate, prior[-1] if prior else 0)


def forecast(state, now, groups, costs):
    left = allowance(state, now)
    expected = sum(projected(state, name, costs[name]) for name in groups)
    if expected > left:
        raise ValueError(f'Forecast {expected:.1f}s exceeds remaining {left:.1f}s. Evidence incomplete.')
    return left


def admit(groups, costs):
    directory = runpy.run_path(str(DEV/'adp.py'))['home']()
    if directory:
        record = runpy.run_path(str(DEV/'effort.py'))['record_for'](directory.parents[1])
        try:
            with ledger(directory, record) as state:
                forecast(state, time.monotonic(), groups, costs)
        except ValueError as error:
            raise SystemExit('Acceptance: '+str(error)) from None


def begin(state, now, name, estimate):
    left = forecast(state, now, [name], {name:estimate})
    if not state['running']:
        state['since'] = now
    key = uuid.uuid4().hex
    state['running'][key] = dict(group=name, start=now)
    return key, now + left, state['development']


def finish(state, now, key, result):
    run = state['running'].pop(key)
    state['runs'].append(dict(run, seconds=now-run['start'], result=result))
    if not state['running']:
        state['spent'] += now-state.pop('since')


@contextmanager
def ledger(directory, record):
    path = directory/(record['plan']+'.clock.json')
    with path.with_suffix('.lock').open('a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        identity = [record['baseline'], record['review']['started']]
        state = (json.loads(path.read_bytes()) if path.exists() else
                 dict(scope=identity, development=0, spent=0, running={}, runs=[]))
        if state['scope'] != identity:
            raise ValueError('Different plan baseline')
        yield state
        with tempfile.NamedTemporaryFile(dir=directory, mode='w', delete=False) as out:
            json.dump(state, out)
        os.replace(out.name, path)


def interrupted(signum, frame):
    raise SystemExit(128+signum)


def stop_group(process):
    # Keep the unreaped leader until the final signal. A child may ignore TERM.
    try:
        os.killpg(process.pid, signal.SIGTERM)
        time.sleep(.25)
        os.killpg(process.pid, signal.SIGKILL)
    except ProcessLookupError:
        pass
    process.wait()


def supervise(command, deadline, development):
    process = sp.Popen(command, start_new_session=True, stdin=sp.DEVNULL,
                       env=dict(os.environ, SOHUB_CHECK_CHILD=str(os.getpid())))
    prior = signal.signal(signal.SIGTERM, interrupted)
    try:
        warning = deadline - development * .2
        try:
            return process.wait(timeout=max(0, warning-time.monotonic()))
        except sp.TimeoutExpired:
            notice('80% of development time used. No speculative reruns.')
        try:
            return process.wait(timeout=max(0, deadline-time.monotonic()))
        except sp.TimeoutExpired:
            notice('Time cap reached. Stopped, evidence incomplete.')
            return 124
    finally:
        signal.signal(signal.SIGTERM, signal.SIG_IGN)
        try:
            if process.returncode is None:
                stop_group(process)
        finally:
            signal.signal(signal.SIGTERM, prior)


def run(directory, record, name, command, estimate):
    if directory is None:
        return sp.run(command, start_new_session=True, stdin=sp.DEVNULL,
                      env=dict(os.environ, SOHUB_CHECK_CHILD=str(os.getpid()))).returncode
    with ledger(directory, record) as state:
        key, deadline, development = begin(state, time.monotonic(), name, estimate)
    result = 'interrupted'
    try:
        result = supervise(command, deadline, development)
        return result
    finally:
        with ledger(directory, record) as state:
            finish(state, time.monotonic(), key, result)


def cost_alerts(report, budget, readings):
    policy = runpy.run_path(str(DEV/'budget.py'))
    high = policy['crossed'](report['total'], budget)
    if high:
        notice('Token or call threshold reached: '+', '.join(high))
    if report['gaps']:
        notice('Partial usage counters')
    for provider in ('codex', 'claude'):
        rows = [line for line in readings.splitlines() if line.startswith(provider+' · ')]
        remaining = [float(m[1]) for line in rows
                     if (m := re.search(r' min · (\d+(?:\.\d+)?)% left', line))]
        if not remaining or len(remaining) < len(rows):
            notice(provider+' quota unknown')
        if remaining and min(remaining) <= 20:
            notice(f'{provider} last reported quota {min(remaining):g}% left')


def snapshot(root, record):
    budget = runpy.run_path(str(DEV/'budget.py'))
    report = budget['EFFORT']['collect'](root, record, record['review']['started'], time.time())
    try:
        readings = sp.check_output([sys.executable,'-IB','scripts/dev/quota.py','status'],
                                   cwd=root, text=True, timeout=5, stderr=sp.DEVNULL)
    except (OSError, sp.SubprocessError):
        readings = ''
    cost_alerts(report, budget['settings'](record), readings)
    return dict(at=time.time(), total=report['total'], gaps=report['gaps'], quota=readings)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    commands = parser.add_subparsers(dest='action', required=True)
    setup = commands.add_parser('set')
    setup.add_argument('seconds', type=int)
    setup.add_argument('--spent', type=int, default=0, help='Additional external test seconds')
    commands.add_parser('report')
    commands.add_parser('run').add_argument('group')
    args = parser.parse_args()
    os.umask(0o077)
    directory = runpy.run_path(str(DEV/'adp.py'))['home']()
    if directory is None and args.action != 'run':
        raise ValueError('No supervised plan')
    if directory:
        root = directory.parents[1]
        record = runpy.run_path(str(DEV/'effort.py'))['record_for'](root)
    else:
        record = None
    if args.action == 'run':
        command = ['bash', 'scripts/dev/checks.sh', args.group]
        if args.group == 'manifest':
            command = [sys.executable, '-IB', 'tests/version-manifest.py']
        estimate = runpy.run_path(str(DEV/'matrix.py'))['COST'].get(args.group, 1)
        return run(directory, record, args.group, command, estimate)
    sp.run([sys.executable, '-IB', DEV/'authority.py', '--hook', 'verify'], check=True, stdout=sp.DEVNULL)
    sample = snapshot(root, record)
    with ledger(directory, record) as state:
        if args.action == 'set':
            elapsed = time.time()-record['review']['started']
            if (state['running'] or args.seconds < max(1,state['development']) or args.spent < 0
                    or args.seconds+args.spent+state['spent'] > elapsed):
                raise ValueError('Use cumulative active development seconds, excluding checks and waits')
            state['development'] = args.seconds
            state['spent'] += args.spent
        state.setdefault('samples', []).append(sample)
        left = allowance(state, time.monotonic())
        dev = state['development']
        failed = sum(item['result'] != 0 for item in state['runs'])
        print(f'Development {dev}s. Checks {dev-left:.2f}s. Remaining {left:.2f}s. '
              f'Attempts {len(state["runs"])}. Failures {failed}. Active {len(state["running"])}.')
        if left <= .2*dev:
            notice('80% threshold reached or budget unavailable')
        if left < 0:
            return 1


if __name__ == '__main__':
    try:
        sys.exit(main())
    except (OSError, KeyError, ValueError, sp.SubprocessError) as error:
        sys.exit('Acceptance: '+str(error))
