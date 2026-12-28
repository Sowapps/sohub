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


def release_checks(directory, record, revision):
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
    for suite in receipt['checks']:
        require(re.fullmatch('[a-z0-9-]+', suite))
        logs = [p for d in {directory.parent/'checks', path.parent} for p in d.glob(revision[:10]+'-'+suite+'-*.log')]
        require(logs)
        newest = max(logs, key=lambda p:p.stat().st_mtime_ns)
        require(newest.resolve() == newest)
        with newest.open('rb') as handle:
            require(handle.readline() == f'Start {revision} {suite}\n'.encode())
            handle.seek(max(0,newest.stat().st_size-160))
            tail = handle.read().splitlines()
            require(tail and re.fullmatch(rb'End '+suite.encode()+rb' [0-9]+s exit 0',tail[-1]))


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
    return data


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


def assess(directory, record, revision, phase, now=None, quiet=False):
    """Incomplete delivery is allowed only with an explicit disposition for every open item."""
    data = baseline(directory, record)
    lots = data['criteria']
    keys = {key: i for i, group in enumerate(lots) for key in group}
    start = record['review']['started']
    now = time.time() if now is None else now
    entries = location(directory, record['plan'], 'events.jsonl')
    latest, opened, ended, actual = {}, {}, {}, {}
    previous = start
    for line in read(entries).splitlines():
        event = json.loads(line, object_pairs_hook=unique)
        at = event['at']
        require(previous <= at <= now)
        previous = at
        status = event['status']
        if status in ('start', 'finish', 'reopen'):
            i = event['lot'] - 1
            require(1 <= event['lot'] <= len(lots))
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
                ended[i] = at
                actual[i] = actual.get(i,0) + at - opened[i]
            continue
        key = event['id']
        require(key in keys and keys[key] in opened and keys[key] not in ended)
        require(status in ('passed', 'blocked', 'failed'))
        if status != 'passed':
            require(all(text(event[f]) for f in ('owner', 'impact', 'remedy', 'check')))
        latest[key] = event
    passed = set()
    for key, event in latest.items():
        if event['status'] == 'passed' and event['revision'] == revision:
            check_proof(directory, event, revision)
            passed.add(key)
    missing = set(keys) - latest.keys()
    stale = {k for k, item in latest.items() if item['status'] == 'passed'} - passed
    partial = len(passed) != len(keys) or len(ended) != len(lots)
    if phase != 'work':
        require(not missing and not stale and len(opened) == len(lots))
        if phase in ('close', 'suspend'):
            require(len(ended) == len(lots))
            require(not partial or phase == 'suspend')
        elif partial:
            require(record['review'].get('delivery') == 'partial')
    if quiet:
        return not partial
    print(f'Acceptance {len(passed)}/{len(keys)} · missing {len(missing)} · stale {len(stale)} ·',
          'incomplete' if partial else 'complete')
    for i, group in enumerate(lots):
        elapsed = actual.get(i,0) + (now-opened[i] if i in opened and i not in ended else 0)
        duration = f'{elapsed/60:.1f} min' if i in opened else 'pending'
        print(f'Lot {i+1}: {len(passed.intersection(group))}/{len(group)}',
              data['card']['lots'][i]['duration'], duration)
    return not partial


def append(directory, record, event):
    path = location(directory, record['plan'], 'events.jsonl')
    event['at'] = int(time.time())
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
            data = baseline(directory, record)
            path = location(directory, record['plan'], 'events.jsonl')
            events = [json.loads(row) for row in read(path).splitlines()] if path.exists() else []
            started = {e['lot'] for e in events if e['status'] == 'start'}
            ended = set()
            for entry in events:
                if entry['status'] == 'finish':
                    ended.add(entry['lot'])
                if entry['status'] == 'reopen':
                    ended.discard(entry['lot'])
            groups = data['criteria']
            if args[0] in ('start', 'finish', 'reopen') and len(args) == 2:
                lot = int(args[1])
                require(1 <= lot <= len(groups) and (lot in ended) == (args[0] == 'reopen'))
                require((lot in started) == (args[0] != 'start'))
                if args[0] == 'finish':
                    require(set(groups[lot-1]) <= {e.get('id') for e in events})
                event = dict(status=args[0], lot=lot)
            else:
                status, key = args[:2]
                require(any(key in groups[i-1] for i in started - ended))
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
            if events:
                assess(directory, record, head, 'work', quiet=True)
            append(directory, record, event)
    assess(directory, record, head, 'work')


if __name__ == '__main__':
    root = Path(__file__).resolve().parents[2]
    try:
        command(root, sys.argv[1:])
    except (OSError, KeyError, ValueError, TypeError):
        sys.exit('Check the approved scope and private observations.')
