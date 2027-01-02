#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Check a private approved scope and its append-only observations. Never print their contents."""
import hashlib
import json
import os
from pathlib import Path
import re
import runpy
import subprocess as sp
import sys
import time


def require(condition):
    if not condition:
        raise ValueError('Missing or inconsistent delivery evidence')


def text(value):
    return isinstance(value, str) and bool(value.strip())


def read(path):
    require(path.is_file() and path.resolve() == path and not path.stat().st_mode & 0o077)
    return path.read_bytes()


def location(directory, plan, suffix):
    require(re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9-]{0,63}', plan))
    return directory / (plan + '.' + suffix)


def unique(pairs):
    fields = dict(pairs)
    require(len(fields) == len(pairs))
    return fields


def newest_log(folders, revision, suite):
    """Include both checkouts. A tie, redirection or backdated change is inconclusive."""
    require(re.fullmatch('[a-z0-9-]+', suite))
    logs = {}
    for folder in folders:
        require(folder.resolve() == folder)
        if not folder.exists():
            continue
        prefix = revision[:10]+'-'+suite+'-'
        for path in folder.iterdir():
            if path.name.startswith(prefix) and path.suffix in ('.log', '.attempt'):
                require(path.is_file() and path.resolve() == path)
                stat = path.stat()
                logs[path] = (stat.st_ctime_ns, stat.st_mtime_ns)
    require(logs)
    newest = max(logs, key=logs.get)
    require(newest.suffix == '.log' and all(c < logs[newest][0] and m < logs[newest][1]
                                            for path, (c, m) in logs.items() if path != newest))
    return newest


def suite_stamp(path, revision, suite, context):
    """Bind the entire private runner log, including its identity, to a release context."""
    require(re.fullmatch('[a-f0-9]{64}', context))
    before = path.stat()
    raw = read(path)
    lines = raw.splitlines()
    require(lines and lines[0] == f'Start {revision} {suite}'.encode())
    end = re.fullmatch(rb'End '+suite.encode()+rb' ([0-9]+)s exit 0', lines[-1])
    require(end and before.st_ctime_ns == path.stat().st_ctime_ns)
    identity = [revision, suite, context, path.name, before.st_ino, before.st_ctime_ns,
                hashlib.sha256(raw).hexdigest()]
    return int(end[1]), hashlib.sha256(json.dumps(identity).encode()).hexdigest()


def source_revision(folder, folders, revision, suite):
    """Keep the original log. Never skip a newer attempt, even an interrupted one."""
    if suite not in {'codex', 'claude', 'terminal', 'outage', 'tooling', 'console', 'restore'}:
        return revision
    pattern = re.compile(r'[a-f0-9]{10}-'+suite+r'-[^-]+\.(?:attempt|log)')
    candidates = [p for directory in folders if directory.exists() for p in directory.iterdir()
                  if pattern.fullmatch(p.name)]
    if not candidates or any(p.name.startswith(revision[:10]+'-') for p in candidates):
        return revision
    latest = max(candidates, key=lambda p:p.stat().st_ctime_ns)
    require(latest.suffix == '.log' and latest.parent == folder and latest.resolve() == latest)
    with latest.open('rb') as stream:
        origin = re.fullmatch(rb'Start ([0-9a-f]{40}) '+suite.encode()+rb'\n', stream.readline(120))
    require(origin)
    previous = origin[1].decode()
    matrix = runpy.run_path(str(Path(__file__).with_name('matrix.py')))
    try:
        changes = matrix['diff'](folder.parent.parent, previous, revision)
    except sp.CalledProcessError:
        raise ValueError('Unrelated evidence') from None
    require(changes == {matrix['PHONE']: True})
    return previous


def reusable(folder, folders, revision, suite, context):
    source = source_revision(folder, folders, revision, suite)
    log = newest_log(folders, source, suite)
    require(log.parent == folder)
    seconds, stamp = suite_stamp(log, source, suite, context)
    require(read(log.with_suffix('.proof')) == stamp.encode())
    return seconds, stamp


def release_checks(root, directory, record, revision, action):
    """Recompute the minimum on the publishing checkout, independently of the receipt."""
    matrix = runpy.run_path(str(Path(__file__).with_name('matrix.py')))
    require(not sp.check_output(['git', 'status', '--porcelain', '--untracked-files=all',
                                 '--ignore-submodules=none'], cwd=root))
    require(sp.check_output(['git', 'rev-parse', 'HEAD'], cwd=root).decode().strip() == revision)
    review = record['review']
    require(text(review['impact']))
    stable = review.get('stable_checks') is True
    minimum, impact_digest = (matrix['STABLE'], None) if stable else matrix['selection'](root,directory,record,revision)
    if not minimum:
        require(action in ('publish', 'suspend', 'close') and review['checks'] == {}
                and 'matrix' not in review and 'matrix_digest' not in review)
        return
    if action == 'deploy' and not (impact_digest and matrix['IMPACT']['deployable'](minimum)):
        minimum = minimum.union(matrix['INTEGRATED'])
    receipt = matrix_receipt(directory, record, revision)
    if impact_digest:
        require(receipt.get('impact_digest') == impact_digest and set(receipt['checks']) == minimum)
    if stable:
        require(receipt['mode']=='stable')
    require(receipt['base'] == record['base'] and receipt['baseline'] == record['baseline'])
    require(minimum <= receipt['checks'].keys())
    if receipt['mode'] == 'stable':
        require(matrix['STABLE'] <= receipt['checks'].keys())


def matrix_receipt(directory, record, revision):
    """Refuse a stale matrix or a later failed or interrupted required run."""
    review = record['review']
    relative = Path(review['matrix'])
    require(not relative.is_absolute() and '..' not in relative.parts)
    path = directory.parent / relative
    require(path.parent.name == 'checks' and path.resolve() == path)
    raw = path.read_bytes()
    require(hashlib.sha256(raw).hexdigest() == review['matrix_digest'])
    receipt = json.loads(raw, object_pairs_hook=unique)
    require(receipt['revision'] == revision and receipt['mode'] in ('release', 'stable')
            and receipt['failed'] == [] and receipt['checks'] and receipt['checks'] == review['checks'])
    folders = {directory.parent/'checks', path.parent}
    reused = receipt.get('reused', {})
    require(isinstance(receipt['checks'], dict) and isinstance(reused, dict) and reused.keys() <= receipt['checks'].keys())
    if reused:
        require(receipt['mode'] == 'release' and not reused.keys() & set(receipt['retried']))
        selected = receipt['selected']
        require(isinstance(selected, list) and len(selected) == len(receipt['checks'])
                and set(selected) == receipt['checks'].keys())
        shares = runpy.run_path(str(Path(__file__).with_name('review.py')))['SHARES']
        matrix = runpy.run_path(str(Path(__file__).with_name('matrix.py')))
        require({*shares, 'endurance'} <= receipt['checks'].keys()
                or receipt['checks'].keys() <= matrix['FOCUSED'])
    for suite, seconds in receipt['checks'].items():
        if suite in reused:
            require(reusable(path.parent, folders, revision, suite, receipt['context']) == (seconds, reused[suite]))
            continue
        newest = newest_log(folders, revision, suite)
        with newest.open('rb') as handle:
            require(handle.readline() == f'Start {revision} {suite}\n'.encode())
            handle.seek(max(0,newest.stat().st_size-160))
            tail = handle.read().splitlines()
            require(tail and re.fullmatch(rb'End '+suite.encode()+rb' [0-9]+s exit 0',tail[-1]))
    return receipt


def baseline(directory, record):
    raw = read(location(directory, record['plan'], 'scope.json'))
    require(hashlib.sha256(raw).hexdigest() == record['baseline'])
    data = json.loads(raw, object_pairs_hook=unique)
    lots = data['card']['lots']
    criteria = data['criteria']
    require(text(data['go']) and text(data['source']) and isinstance(lots, list) and lots
            and isinstance(criteria, list) and len(lots) == len(criteria))
    seen = set()
    for lot, group in zip(lots, criteria):
        require(all(text(lot[k]) for k in ('name', 'result', 'duration')))
        require(isinstance(group, dict) and group and not seen.intersection(group))
        require(all(text(key) and text(description) for key, description in group.items()))
        seen.update(group)
    if 'resumption' in data:
        require('dependencies' in data and len(lots) >= 3)
    if 'minimum' in data:
        minimum_window(data, record)
    if 'dependencies' in data:
        schedule(data, None)
    return data


def schedule(data, window):
    module = runpy.run_path(str(Path(__file__).with_name('continuation.py')))
    return module['Schedule'](data, window)


def minimum_window(data, record):
    """Lot numbers in the frozen scope are one-based. Time comes from the original GO."""
    config = data['minimum']
    size = len(data['criteria'])
    require(isinstance(config, dict) and set(config) == {'minutes', 'delivery', 'opening'}
            and all(type(value) is int for value in config.values())
            and config['minutes'] > 0 and size >= 3
            and config['opening'] == size and config['delivery'] == size - 1)
    return record['review']['started'] + config['minutes'] * 60, size - 2, size - 1


def next_lot(window, opened, ended, now):
    """Select the only lot that may begin. An active lot is never preempted."""
    cutoff, delivery, opening = window
    if opened.keys() != ended.keys() or opening in ended:
        return None
    if delivery in ended:
        return opening
    return delivery if now >= cutoff else len(ended)


def check_proof(directory, entry, revision):
    require(entry['revision'] == revision and re.fullmatch('[a-f0-9]{40}', revision))
    path = Path(entry['file'])
    require(len(path.parts) == 1 and not path.is_absolute())
    data = read(directory / path)
    require(hashlib.sha256(data).hexdigest() == entry['digest'])
    report = json.loads(data, object_pairs_hook=unique)
    require(report['revision'] == revision)
    case = report['cases'][entry['id']]
    require(isinstance(case, dict) and text(case['success']) and text(case['refusal'])
            and case['success'].strip() != case['refusal'].strip() and text(case['source']) and case['passed'] is True)


def assess(directory, record, revision, phase, now=None, quiet=False, candidate=None):
    """Incomplete delivery is allowed only with an explicit disposition for every open item."""
    data = baseline(directory, record)
    lots = data['criteria']
    keys = {key: i for i, group in enumerate(lots) for key in group}
    start = record['review']['started']
    now = time.time() if now is None else now
    entries = location(directory, record['plan'], 'events.jsonl')
    latest, opened, ended, actual = {}, {}, {}, {}
    window = minimum_window(data, record) if 'minimum' in data else None
    scheduler = schedule(data, window) if 'dependencies' in data else None
    untimed_delivery = None
    waived = False
    previous = start
    events = [json.loads(line, object_pairs_hook=unique) for line in read(entries).splitlines()] if entries.exists() else []
    if candidate is not None:
        events.append(candidate)
    require(start <= now)
    for event in events:
        at = event['at']
        require(type(at) in (int, float))
        require(previous <= at <= now)
        previous = at
        status = event['status']
        if status == 'unblock':
            key = event['id']
            require(scheduler and text(event.get('source')) and key in keys)
            scheduler.unblock(key, event['source'], keys[key], opened, ended, latest, at)
            continue
        if scheduler and status in ('start', 'delivery', 'reopen'):
            require(type(event['lot']) is int)
            require(scheduler.choose(opened, ended, latest, at, waived) == (status, event['lot']-1))
        if status == 'waive-opening':
            require(window and next_lot(window, opened, ended, at) == window[2]
                    and not waived and text(event.get('source')))
            waived = True
            continue
        # Explicit boundary for an approved plan without a minimum. Unlike
        # the timed mode this never carries forward unfinished regular work.
        if status == 'delivery':
            require(window is None and untimed_delivery is None and len(lots) >= 2)
            require(type(event['lot']) is int and event['lot'] == len(lots)-1)
            untimed_delivery = len(lots)-2
            require(set(opened) == set(ended) == set(range(untimed_delivery)))
            status = 'start'
        if status in ('start', 'finish', 'reopen'):
            require(type(event['lot']) is int)
            i = event['lot'] - 1
            if untimed_delivery is not None:
                require(i >= untimed_delivery and status != 'reopen')
                if i > untimed_delivery:
                    require(untimed_delivery in ended)
            if window and not scheduler and status != 'finish':
                require(not waived and status == 'start' and next_lot(window, opened, ended, at) == i)
            require(1 <= event['lot'] <= len(lots))
            if scheduler:
                scheduler.transition(status, i)
            if status == 'reopen':
                require(i in ended)
                del ended[i]
                opened[i] = at
                continue
            require(i not in ended)
            if status == 'start':
                require(i not in opened)
                opened[i] = at
            else:
                require(i in opened and set(lots[i]) <= latest.keys())
                # Preserve legacy journals. A resumed delivery stays writable
                # until every delivery criterion has evidence for this revision.
                if 'resumption' in data and i == scheduler.delivery:
                    for item in lots[i]:
                        require(latest[item]['status'] == 'passed')
                        check_proof(directory, latest[item], revision)
                ended[i] = at
                actual[i] = actual.get(i,0) + at - opened[i]
            continue
        key = event['id']
        require(key in keys and keys[key] in opened)
        # Revalidate delivered behavior against the integrated revision without
        # pretending earlier lots were running concurrently with delivery.
        delivery_index = window[1] if window else untimed_delivery
        review = delivery_index in opened and delivery_index not in ended
        require(keys[key] not in ended or review)
        require(status in ('passed', 'blocked', 'failed'))
        if scheduler:
            scheduler.advancing(keys[key], key)
        if status != 'passed':
            require(all(text(event[f]) for f in ('owner', 'impact', 'remedy', 'check')))
        latest[key] = event
    passed = set()
    for key, event in latest.items():
        if event['status'] == 'passed' and event['revision'] == revision:
            check_proof(directory, event, revision)
            passed.add(key)
    required = set(range(len(lots)))
    deferred = set()
    if window:
        cutoff, delivery, opening = window
        if delivery in opened or now >= cutoff:
            deferred = set(range(delivery)) - opened.keys()
            required -= deferred
        shipping = phase in ('release', 'publish', 'deploy')
        if shipping:
            require(delivery in opened)
        if waived or (opening not in opened and shipping):
            required.remove(opening)
    elif untimed_delivery is not None and phase in ('release', 'publish', 'deploy'):
        require(untimed_delivery not in ended)
        required.remove(untimed_delivery+1)
    expected = {key for key, i in keys.items() if i in required}
    missing = expected - latest.keys()
    stale = {k for k, item in latest.items() if item['status'] == 'passed'} - passed
    partial = not expected <= passed or not required <= ended.keys()
    choice = scheduler.choose(opened, ended, latest, now, waived) if scheduler else None
    if phase == 'brief':
        return dict(active=[i+1 for i in sorted(opened.keys()-ended.keys())],
                    finished=[i+1 for i in sorted(ended)],
                    next=[choice[0], choice[1]+1] if choice else None,
                    blocked=sorted(k for k,v in latest.items() if v['status']!='passed'),
                    stale=sorted(stale), passed=sorted(passed), missing=sorted(missing),
                    events_digest=hashlib.sha256(json.dumps(events,sort_keys=True).encode()).hexdigest())
    if phase == 'next':
        require(choice is not None)
        return dict(status=choice[0], lot=choice[1]+1)
    if scheduler and phase in ('release', 'publish', 'deploy'):
        require(scheduler.delivery in opened)
        scheduler.check_shipping(opened, ended, latest)
    if phase != 'work':
        require(not missing and not stale and required <= opened.keys())
        if phase in ('close', 'suspend'):
            require(required <= ended.keys())
            require(not partial or phase == 'suspend')
        elif partial:
            require(record['review'].get('delivery') == 'partial')
    if quiet:
        return not partial
    if scheduler:
        print('Next', f'{choice[0]} {choice[1]+1}' if choice else 'none')
        print('Active lots', sorted(i+1 for i in opened.keys() - ended.keys()))
    if window:
        pending = (choice[1] if choice else None) if scheduler else next_lot(window, opened, ended, now)
        active = sorted(set(opened) - ended.keys())
        print('Minimum remaining (seconds)', max(0, int(cutoff - now)), '·',
              'opening waived' if waived else f'active {active[0]+1}' if active else
              f'next {pending+1}' if pending is not None else 'finished' if opening in ended else 'waiting',
              '· carried forward', len(deferred), 'of', len(lots))
    print(f'Acceptance {len(passed)}/{len(expected)} · missing {len(missing)} · stale {len(stale)} ·',
          'incomplete' if partial else 'complete')
    for i, group in enumerate(lots):
        elapsed = actual.get(i,0) + (now-opened[i] if i in opened and i not in ended else 0)
        duration = f'{elapsed/60:.1f} min' if i in opened else 'pending'
        if i in deferred or (waived and i == opening):
            print(f'Lot {i+1}:', 'carried forward' if i in deferred else 'waived')
            continue
        print(f'Lot {i+1}: {len(passed.intersection(group))}/{len(group)}',
              data['card']['lots'][i]['duration'], duration)
    return not partial


def append(directory, record, event, head):
    path = location(directory, record['plan'], 'events.jsonl')
    event['at'] = time.time()
    assess(directory, record, head, 'work', now=event['at'], quiet=True, candidate=event)
    with os.fdopen(os.open(path, os.O_APPEND | os.O_CREAT | os.O_WRONLY | os.O_NOFOLLOW, 0o600), 'a') as out:
        out.write(json.dumps(event) + '\n')
        out.flush()
        os.fsync(out.fileno())


def command(root, args):
    adp = runpy.run_path(str(root/'scripts/dev/adp.py'))
    directory = adp['home']()
    record = json.loads(read(directory/'active.json'))
    head = sp.check_output(['git', 'rev-parse', 'HEAD'], cwd=root, text=True).strip()
    if args:
        sp.run([sys.executable, '-IB', root/'scripts/dev/authority.py', 'edit'], check=True)
        with adp['locked'](directory):
            require(record == json.loads(read(directory/'active.json')))
            if args == ['next']:
                event = assess(directory, record, head, 'next')
            elif args[0] == 'unblock' and len(args) == 3:
                event = dict(status='unblock', id=args[1], source=args[2])
            elif args[0] == 'waive-opening' and len(args) == 2:
                event = dict(status='waive-opening', source=args[1])
            elif args[0] in ('start', 'finish', 'reopen', 'delivery') and len(args) == 2:
                lot = int(args[1])
                event = dict(status=args[0], lot=lot)
            else:
                require(len(args) >= 2)
                status, key = args[:2]
                if status == 'passed' and len(args) == 3:
                    name = args[2]
                    require(Path(name).name == name)
                    digest = hashlib.sha256(read(directory/name)).hexdigest()
                    event = dict(status=status, id=key, revision=head, file=name, digest=digest)
                    check_proof(directory, event, head)
                else:
                    require(status in ('blocked', 'failed') and len(args) == 2)
                    item = json.load(sys.stdin)
                    fields = ('owner', 'impact', 'remedy', 'check')
                    require(set(item) == set(fields) and all(text(item[k]) for k in fields))
                    event = dict(item, status=status, id=key)
            append(directory, record, event, head)
    assess(directory, record, head, 'work')


if __name__ == '__main__':
    root = Path(__file__).resolve().parents[2]
    try:
        command(root, sys.argv[1:])
    except (OSError, KeyError, ValueError, TypeError):
        sys.exit('Check the approved scope and private observations.')
