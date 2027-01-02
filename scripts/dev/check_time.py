#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Track active effort and machine time separately across the plan's checkouts."""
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
CATEGORIES = {'unit': 'tests unitaires', 'integration': 'tests d’intégration',
              'functional': 'tests fonctionnels'}


def notice(message):
    print('Acceptance:', message, file=sys.stderr, flush=True)


def effort(state, elapsed, worker, development, preparation):
    # Older clocks contain a single cumulative declaration and no preparation.
    legacy = {'lead': dict(development=state['development'])} if state['development'] else {}
    workers = state.setdefault('workers', legacy)
    prior = workers.get(worker, {})
    # Only the increment since the new GO consumes this execution's elapsed time.
    elapsed += state.get('carried', {}).get(worker, 0)
    if (development < prior.get('development', 0)
            or preparation is not None and preparation < prior.get('preparation', 0)
            or development + (preparation or prior.get('preparation', 0)) > elapsed):
        raise ValueError('Use cumulative active effort per contributor, excluding execution and waits')
    workers[worker] = dict(development=development, known=preparation is not None,
                           preparation=prior.get('preparation', 0) if preparation is None else preparation)
    state['development'] = sum(row['development'] for row in workers.values())


def preparation_total(state):
    workers = state.get('workers', {})
    if workers and all(row.get('known') for row in workers.values()):
        return sum(row['preparation'] for row in workers.values())


def machine_total(state, now):
    # A legacy clock may have external time outside the recorded attempts.
    seconds = sum(row['seconds'] for row in state['runs'])
    seconds += sum(now-row['start'] for row in state['running'].values())
    return max(seconds, state['spent'])


def projected(state, name, estimate):
    prior = [row['seconds'] for row in state['runs'] if row['group'] == name]
    return max(estimate, prior[-1] if prior else 0)


def forecast(state, now, groups, costs):
    expected = sum(projected(state, name, costs[name]) for name in groups)
    if expected + machine_total(state, now) >= state['development']:
        notice('High projected runtime or missing development effort. Check selection and reuse evidence.')


def admit(groups, costs):
    directory = runpy.run_path(str(DEV/'adp.py'))['home']()
    if directory:
        record = runpy.run_path(str(DEV/'effort.py'))['record_for'](directory.parents[1])
        try:
            with ledger(directory, record) as state:
                forecast(state, time.monotonic(), groups, costs)
        except ValueError as error:
            raise SystemExit('Acceptance: '+str(error)) from None


def reservation(state, now, name, estimate, capacity):
    """Admit under the ledger lock. Concurrent estimates bind unspent time too."""
    if state['running'] and len(state['running']) >= capacity:
        raise ValueError('Host capacity changed, retain completed groups and resample')
    pending = 0
    for job in state['running'].values():
        age = now-job['start']
        if age < 0 or 'reserved' not in job:
            raise ValueError('Reconcile active attempts before admitting more work')
        pending += max(0, job['reserved']-age)
    charge = projected(state, name, estimate)
    remaining = state['development'] - machine_total(state, now) - pending
    if charge <= 0 or charge >= remaining:
        raise ValueError(f'Insufficient allowance for {name}. Need {charge:.1f}s, remaining {remaining:.1f}s')
    return charge


def begin(state, now, name, estimate, category):
    forecast(state, now, [name], {name:estimate})
    if not state['running']:
        state['since'] = now
    key = uuid.uuid4().hex
    state['running'][key] = dict(group=name, start=now, category=category)
    return key


def finish(state, now, key, result):
    run = state['running'].pop(key)
    state['runs'].append(dict(run, seconds=now-run['start'], result=result))
    if not state['running']:
        state['spent'] += now-state.pop('since')
    analyze(state, now)


def analyze(state, now):
    preparation = preparation_total(state)
    development = state['development']
    if preparation is None:
        notice('Missing test preparation effort. Record it for each contributor.')
    elif preparation >= development:
        notice('Preparation must stay below development. Review setup and test-writing effort.')
    if machine_total(state, now) >= development and state['runs']:
        attempts = [row['group'] for row in state['runs']]
        longest = max(state['runs'], key=lambda row: row['seconds'])
        retries = len(attempts) - len(set(attempts))
        notice(f'High runtime or missing development effort. Longest attempt {longest["group"]}. '
               f'Repeated groups {retries}. Review selection, repeats and slow scenarios.')


def durations(state):
    totals = dict.fromkeys(CATEGORIES, 0)
    if state['running'] or state.get('unclassified') or not state['runs']:
        return None
    for row in state['runs']:
        category = row.get('category')
        if category not in totals:
            return None
        totals[category] += row['seconds']
    return totals


def report(state, now):
    totals = durations(state)
    if totals is None:
        notice('Incomplete timing or active group. Do not infer the split.')
    for category, label in CATEGORIES.items():
        value = 'indisponible' if totals is None else f'{totals[category]:.2f} s'
        print(f'{label} · {value}')
    analyze(state, now)


@contextmanager
def ledger(directory, record):
    path = directory/(record['plan']+'.clock.json')
    with path.with_suffix('.lock').open('a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        if (directory/(record['plan']+'.superseded.json')).exists():
            raise ValueError('Previous delivery superseded, recheck active scope')
        identity = [record['baseline'], record['review']['started']]
        state = (json.loads(path.read_bytes()) if path.exists() else
                 dict(scope=identity, development=0, spent=0, running={}, runs=[]))
        if state['scope'] != identity:
            raise ValueError('Different plan baseline')
        # An old --spent increment left no attempt. Preserve the gap on later runs.
        if state['spent'] and not state['runs']:
            state['unclassified'] = True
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
        # A browser fixture may still have a private database to stop. Observe
        # exit without reaping the leader, keeping its process group reserved.
        for _ in range(100):
            if os.waitid(os.P_PID, process.pid, os.WEXITED | os.WNOHANG | os.WNOWAIT):
                break
            time.sleep(.1)
        os.killpg(process.pid, signal.SIGKILL)
    except ProcessLookupError:
        pass
    process.wait()


@contextmanager
def isolated_process(command, **options):
    """Keep cleanup with the script that owns this process group."""
    prior = signal.signal(signal.SIGTERM, interrupted)
    try:
        with sp.Popen(command, start_new_session=True, stdin=sp.DEVNULL, **options) as process:
            try:
                yield process
            finally:
                signal.signal(signal.SIGTERM, signal.SIG_IGN)
                if process.returncode is None:
                    stop_group(process)
    finally:
        signal.signal(signal.SIGTERM, prior)


def runner_environment(root, parent):
    env = dict(os.environ, SOHUB_CHECK_CHILD=str(os.getpid()))
    if 'SOHUB_ARCHIVE_POOL' in env:
        # Only the matrix creates a fresh pool. Never consume a shell's path.
        try:
            args = (parent/'cmdline').read_bytes().split(b'\0')
            if (args[1] != b'-IB' or (parent/'cwd').resolve(strict=True) != root
                    or (parent/'exe').resolve(strict=True) != Path(sys.executable).resolve()
                    or (root/os.fsdecode(args[2])).resolve() != DEV/'matrix.py'):
                env.pop('SOHUB_ARCHIVE_POOL')
        except (OSError, ValueError, IndexError):
            env.pop('SOHUB_ARCHIVE_POOL')
    return env


def supervise(group):
    if not re.fullmatch(r'[a-z][a-z0-9-]*', group):
        raise ValueError('Expected a check group')
    root = DEV.parents[1]
    script = 'tests/version-manifest.py' if group == 'manifest' else 'scripts/dev/checks.sh'
    path = root/script
    if not path.is_file() or path.resolve()!=path:
        raise ValueError('Missing or redirected check script')
    command = [sys.executable,'-IB',script] if group == 'manifest' else ['bash',script,group]
    env = runner_environment(root, Path('/proc',str(os.getppid())))
    # The browser can outlive the shell's EXIT trap. Give its profile a
    # parent-owned directory whose lifetime includes process-group cleanup.
    with tempfile.TemporaryDirectory(prefix='sohub-profile-', dir='/tmp') as scratch:
        env['SOHUB_BROWSER_SCRATCH'] = scratch
        with isolated_process(command, cwd=root, env=env) as process:
            return process.wait()


def run(directory, record, name, estimate, category, capacity=None):
    if directory is None:
        return supervise(name)
    with ledger(directory, record) as state:
        now = time.monotonic()
        if capacity:
            slots = capacity()
            charge = reservation(state, now, name, estimate, slots)
        key = begin(state, now, name, estimate, category)
        if capacity:
            state['running'][key].update(reserved=charge, capacity=slots)
    result = 'interrupted'
    try:
        result = supervise(name)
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
    setup.add_argument('--worker', default='lead', help='Stable private contributor name')
    setup.add_argument('--preparation', type=int, help='Cumulative setup and test-writing effort')
    setup.add_argument('--spent', type=float, default=0, help='Additional external test seconds')
    setup.add_argument('--category', choices=CATEGORIES)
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
        matrix = runpy.run_path(str(DEV/'matrix.py'))
        if directory:
            matrix['authorize_group'](DEV.parents[1],directory,record,args.group)
        estimate = matrix['COST'].get(args.group, 1)
        category = matrix['category'](args.group)
        guarded = directory and 'resumption' in matrix['EVIDENCE']['baseline'](directory, record)
        return run(directory, record, args.group, estimate, category, matrix['capacity'] if guarded else None)
    sp.run([sys.executable, '-IB', DEV/'authority.py', '--hook', 'verify'], check=True, stdout=sp.DEVNULL)
    sample = snapshot(root, record)
    with ledger(directory, record) as state:
        if args.action == 'set':
            elapsed = time.time()-record['review']['started']
            effort(state, elapsed, args.worker, args.seconds, args.preparation)
            if not 0 <= args.spent <= elapsed:
                raise ValueError('Invalid external duration')
            if args.spent:
                state['runs'].append(dict(group='external', seconds=args.spent,
                                          category=args.category, result='unreported'))
                state['spent'] += args.spent
        state.setdefault('samples', []).append(sample)
        report(state, time.monotonic())


if __name__ == '__main__':
    try:
        sys.exit(main())
    except (OSError, KeyError, ValueError, sp.SubprocessError) as error:
        sys.exit('Acceptance: '+str(error))
