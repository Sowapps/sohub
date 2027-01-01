#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Replay an interrupted plan from private files only."""
from pathlib import Path
from tempfile import TemporaryDirectory
import hashlib
import json
import runpy

gate = runpy.run_path(str(Path(__file__).resolve().parents[1]/'scripts/dev/evidence.py'))
revision = 'a'*40
record = dict(plan='Demo', review=dict(started=1, delivery='partial'))
edge = dict(lot=2, requires=1, phase='development', reason='Uses the generated contract')
groups = [dict(contract='contract', draft='draft'), dict(adapter='adapter'),
          dict(manual='manual'), dict(deliver='deliver'), dict(analysis='analysis')]
data = dict(go='approval', source='card', criteria=groups,
            card=dict(lots=[dict(name='work', duration='1 min', result='result')]*5))
gap = dict(status='blocked', owner='lead', check='check', impact='missing', remedy='restore')


def write(name, value):
    body = json.dumps(value).encode()
    file = folder/name
    file.write_bytes(body)
    file.chmod(0o600)
    return hashlib.sha256(body).hexdigest()


def freeze(edges, timed=False):
    data['dependencies'] = edges
    if timed:
        data['minimum'] = dict(minutes=1, delivery=4, opening=5)
    record['baseline'] = write('Demo.scope.json', data)


def passed(key):
    return dict(status='passed', id=key, revision=revision, file='proof', digest=digest)


def run(phase='work', event=None, now=5):
    return gate['assess'](folder, record, revision, phase, now=now, quiet=True, candidate=event)


def reject(phase='work', now=5, **event):
    try:
        run(phase, dict(event, at=now) if event else None, now)
    except ValueError:
        return
    raise AssertionError('Forbidden transition accepted')


def add(event, now=5):
    event = dict(event, at=now)
    run(event=event, now=now)
    with (folder/'Demo.events.jsonl').open('a') as out:
        print(json.dumps(event), file=out)
    (folder/'Demo.events.jsonl').chmod(0o600)


def advance(lot, status='start', now=5):
    event = run('next', now=now)
    assert event == dict(lot=lot, status=status)
    add(event, now)


def finish(lot, now=5):
    add(dict(status='finish', lot=lot), now)


def interrupt():
    advance(1)
    add(passed('draft'))
    add(dict(gap, id='contract'))
    finish(1)


def prepare(directory):
    global folder, digest
    folder = Path(directory)
    case = dict(source='exercise', passed=True, success='ok', refusal='refused')
    digest = write('proof', dict(revision=revision, cases={k:case for group in groups for k in group}))


with TemporaryDirectory() as directory:
    prepare(directory)
    for invalid in ([edge,edge], [dict(edge,reason=' ')], [dict(edge,requires=2)],
                    [dict(edge,lot=4)], [dict(edge,phase='unknown')]):
        freeze(invalid)
        reject()
    freeze([edge])
    reject(status='start', lot=2)
    interrupt()
    reject(status='start', lot=2)
    reject('close')
    reject('suspend')
    advance(3)
    reject('next')
    add(passed('manual'))
    finish(3)
    reject(status='delivery', lot=4)
    reject(status='reopen', lot=1)
    unlock = dict(status='unblock', id='contract', source='verified recovery receipt')
    reject(**dict(unlock, source=''))
    add(unlock)
    reject(**unlock)
    advance(1, 'reopen')
    reject(status='finish', lot=1)
    reject(**passed('draft'))
    add(dict(gap, id='contract'))
    finish(1)
    reject(**unlock)
    reject(**dict(unlock, source='  ' + unlock['source']))
    reject('next')
    add(dict(unlock, source='second recovery receipt'))
    advance(1, 'reopen')
    add(passed('contract'))
    finish(1)
    reject(**unlock)
    advance(2)
    add(passed('adapter'))
    finish(2)
    advance(4, 'delivery')
    add(passed('deliver'))
    run('publish')
    finish(4)
    reject('close')
    advance(5)
    add(passed('analysis'))
    finish(5)
    assert run('close')
    reject('next')

with TemporaryDirectory() as directory:
    prepare(directory)
    freeze([dict(edge, phase='shipment')])
    interrupt()
    advance(2)
    advance(3)
    add(passed('manual'))
    finish(3)
    add(passed('adapter'))
    finish(2)
    advance(4, 'delivery')
    add(passed('deliver'))
    reject('publish')
    reject('deploy')
    add(passed('contract'))
    run('publish')

with TemporaryDirectory() as directory:
    prepare(directory)
    freeze([edge], timed=True)
    interrupt()
    reject('next')
    reject(status='start', lot=3)
    advance(4, now=61)
    add(passed('deliver'), 61)
    finish(4, 61)
    advance(5, now=61)

print('Continuation OK')
