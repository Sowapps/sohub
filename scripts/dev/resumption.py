# @author Florent HAZARD <f.hazard@sowapps.com>
"""Continue an undelivered candidate under a new, expressly approved revision."""
import fcntl
import hashlib
import json
import os
from pathlib import Path
import runpy
import subprocess
import time
from uuid import UUID


def require(condition):
    if not condition:
        raise ValueError('Unverified delivery continuation')


def decision(scope):
    receipt = scope['approval_receipt']
    card = receipt['card']
    answer, = receipt['go']['messages']
    require(card['plan'] == scope['card'] and receipt['go']['pages'] == 1
            and receipt['go']['id'] == answer['id'] and answer['id'] in scope['go']
            and answer['in_reply_to'] == scope['source']
            and receipt['receipt'].splitlines()[0] == 'Accepted by SoHub: ' + scope['source']
            and answer['answers'] == [dict(id='decision', values=['GO'])])
    return tuple(UUID(value) for value in (card['contact'], scope['source'], answer['id']))


def amendment(previous, current, old, new, events, clock):
    """A fresh GO can continue a blocked delivery, never grant new host rights."""
    origin, target = previous['card'], current['card']
    require(origin['key'] == target['key'] and type(target['version']) is int
            and target['version'] > origin['version']
            and new['plan'] == target['key'] + '-V' + str(target['version'])
            and new['plan'] != old['plan'] and new['approval'] == old['approval'] == 'GO'
            and new['evidence'] == current['go'] and 'edit' in new['scope']
            and set(new['scope']) <= set(old['scope'])
            and isinstance(new.get('tags', {}), dict)
            and all(name in old.get('tags', {}) and old['tags'][name] == commit
                    for name, commit in new.get('tags', {}).items())
            and all(new[k] == old[k] for k in ('base', 'holder', 'version'))
            and events[-1]['at'] <= new['review']['started'] <= time.time())
    contact, source, answer = decision(previous)
    recipient, proposal, go = decision(current)
    require(contact == recipient and len({source, answer, proposal, go}) == 4)
    latest = {event['id']: event for event in events if 'id' in event}
    require(len(previous['criteria']) >= 2 and
            any(latest.get(k, {}).get('status') in ('failed', 'blocked')
                    for k in previous['criteria'][-2]))
    require(clock['scope'] == [old['baseline'], old['review']['started']] and not clock['running'])
    return dict(clock, scope=[new['baseline'], new['review']['started']], carried=carried_effort(clock))


def carried_effort(clock):
    workers = clock.get('workers', {'lead': dict(development=clock['development'])})
    return {name: row['development'] + row.get('preparation', 0) for name, row in workers.items()}


def resume(policy, directory, plan, checkout):
    """Commit through one atomic replacement. Earlier receipts stay read-only."""
    evidence = runpy.run_path(str(Path(__file__).with_name('evidence.py')))
    read = evidence['read']
    active = directory/'active.json'
    with policy['locked'](directory):
        old = json.loads(read(active), object_pairs_hook=evidence['unique'])
        policy['require_owner'](old)
        policy['available'](directory, plan)
        require(not os.path.lexists(directory/(plan+'.superseded.json')))
        pending = directory/(plan+'.pending.json')
        new = json.loads(read(pending), object_pairs_hook=evidence['unique'])
        require('keyboard_card' not in new and 'verified' not in new)
        require(new['plan'] == plan and policy['git']('rev-parse', 'HEAD') == old['base'])
        previous = evidence['baseline'](directory, old)
        current = evidence['baseline'](directory, new)
        link = current['resumption']
        require(len(current['criteria']) >= 3 and link['plan'] == old['plan'] and link['baseline'] == old['baseline']
                and 'dependencies' in current and not (directory/(plan+'.events.jsonl')).exists())
        head = link['candidate']
        def git(*args):
            return subprocess.check_output(['git', *args], cwd=checkout, text=True).strip()
        require(git('rev-parse', 'HEAD') == head and not git('status', '--porcelain'))
        git('merge-base', '--is-ancestor', old['base'], head)
        evidence['assess'](directory, old, head, 'work', quiet=True)
        journal = read(directory/(old['plan']+'.events.jsonl'))
        require(hashlib.sha256(journal).hexdigest() == link['journal'])
        events = [json.loads(row) for row in journal.splitlines()]
        require(any(row.get('revision') == head and row['status'] == 'passed' for row in events))
        source = directory/(old['plan']+'.clock.json')
        with source.with_suffix('.lock').open('a') as lock:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
            data = read(source)
            require(hashlib.sha256(data).hexdigest() == link['clock'])
            carried = amendment(previous, current, old, new, events, json.loads(data))
            # Retry a pre-commit interruption only if both prepared files still match.
            archive = directory/(old['plan']+'.superseded.json')
            if not archive.exists():
                os.link(active, archive, follow_symlinks=False)
            require(read(archive) == read(active))
            target = directory/(plan+'.clock.json')
            if not target.exists():
                with target.open('x') as out:
                    json.dump(carried, out)
            require(json.loads(read(target)) == carried)
            os.replace(pending, active)
