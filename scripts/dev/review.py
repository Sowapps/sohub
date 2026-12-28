#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Read local evidence without printing private prompts, plans or command lines."""
import collections
from datetime import date
import json
from pathlib import Path
import re
import runpy
import statistics
import subprocess as sp
import sys
import time

ROOT = Path(__file__).resolve().parents[2]


SHARES = ('archive-core', 'archive-access1', 'archive-access2', 'archive-phone', 'archive-web1', 'archive-web2', 'archive-web3')


def outcomes(folder, revision):
    runs = collections.defaultdict(list)
    for path in sorted(folder.glob(revision[:10]+'-*.log'), key=lambda p:p.stat().st_mtime):
        with path.open('rb') as stream:
            first = stream.readline(160).decode(errors='replace').strip()
            stream.seek(max(0,path.stat().st_size-256))
            lines = stream.read().decode(errors='replace').splitlines()
        match = re.fullmatch(r'Start '+revision+r' ([a-z]+(?:-[a-z]+[0-9]?)?)', first)
        if not match:
            continue
        name = match[1]
        end = re.fullmatch(r'End '+name+r' (\d+)s exit (\d+)', lines[-1] if lines else '')
        runs[name].append((int(end[1]),int(end[2])) if end else (None,None))
    # The shares of the archive exercise together are the archive exercise. One missing or failed share proves nothing.
    shares = {name: runs.pop(name) for name in [*runs] if name.startswith('archive-')}
    if shares:
        last = [shares[name][-1] if name in shares else (None,None) for name in SHARES]
        whole = all(status == 0 for _, status in last)
        failed = [row for row in last if row[1]]
        # A complete run never hides a share that failed, and an incomplete set never replaces a complete run.
        if whole or failed or 'archive' not in runs:
            runs['archive'].append((max(row[0] for row in last),0) if whole else failed[0] if failed else (None,None))
    return runs


def findings(runs):
    for name, attempts in sorted(runs.items()):
        seconds, status = attempts[-1]
        if len(attempts)>1:
            yield f'{name} repeated {len(attempts)} times. Explain the retry or fix the runner.'
        if status is None:
            yield f'{name} in progress or incomplete.'
        elif status != 0:
            yield f'{name} failed after {seconds}s (exit {status}).'
        else:
            yield f'{name} passed in {seconds}s.'


def compare(samples):
    if not samples:
        yield 'No deployment measurements yet.'
        return
    last = samples[-1]
    if last['mode']=='code' and last['built']:
        yield 'Unexpected runtime build during a code delivery.'
    if last['mode']=='code' and last['infrastructure_changed']:
        yield 'Unrelated service replacement during a code delivery.'
    peers = [r['seconds'] for r in samples[:-1] if r['mode']==last['mode'] and r['ok']]
    if len(peers)>=3:
        typical = statistics.median(peers[-5:])
        if last['seconds']>typical*1.5:
            yield f"Slower than the recent median of {typical:.1f}s. Inspect the critical path."
    if not last['ok']:
        yield 'Last deployment failed. Confirm the serving revision before retrying.'
    yield f"Latest {last['mode']} deployment {last['seconds']:.1f}s, {len(peers)} comparable successes."


def baseline(samples):
    for name in sorted(samples):
        times = [duration for duration, status in samples[name] if status == 0]
        if times:
            yield f'{name} median {statistics.median(times[-5:]):.1f}s ({min(len(times),5)} comparable successes).'


def changes(root,base,head):
    def names(*args):
        return sp.check_output(['git','diff','--name-only',*args,'--'],cwd=root,text=True).splitlines()
    return names(base,head), names(head)


def blockers(review):
    """Check actionable private handoffs without disclosing their content."""
    rows = review.get('blockers', [])
    if not isinstance(rows, list) or any(
        not isinstance(row, dict) or any(not isinstance(row.get(key), str) or not row[key].strip()
        for key in ('impact', 'remedy', 'owner', 'check')) for row in rows
    ):
        raise ValueError('Each blocker needs impact, remedy, owner and recovery check.')
    return len(rows)



def decisions(review, root=ROOT):
    """Verify private locators and their public evidence without printing either."""
    rows = review.get('decisions')
    if rows is None:
        return 'Decision trace unavailable. Review sources before relying on an earlier interpretation.'
    fields = {'date','origin','source','scope','interpretation','supersedes','record','check'}
    invalid = 'Incomplete decision trace. Inspect the private record.'
    if not isinstance(rows,list) or not rows:
        raise ValueError(invalid)
    tracked = set(sp.check_output(['git','ls-files','-z'],cwd=root,text=True).split('\0'))
    for row in rows:
        if (not isinstance(row,dict) or set(row)!=fields
                or not all(isinstance(value,str) and value.strip() for value in row.values())
                or row['origin'] not in ('operator','observation','proposal','implementation')):
            raise ValueError(invalid)
        try:
            date.fromisoformat(row['date'])
        except ValueError:
            raise ValueError(invalid) from None
        for field in ('record','check'):
            path = root/row[field]
            if row[field] not in tracked or path.resolve()!=path or not path.is_file():
                raise ValueError(invalid)
    return f'{len(rows)} decision sources linked to tracked records and checks. Confirm meaning against originals.'


def release_action(phase):
    return {'release': 'publish', 'close': 'close', 'suspend': 'suspend'}[phase]


def main(phase):
    local = ROOT/'local'
    supervisor = local/'supervisor'
    path = supervisor/'active.json'
    head = sp.check_output(['git','rev-parse','HEAD'],cwd=ROOT,text=True).strip()
    print(phase, head[:10])
    journal = local/'forge/deployments.jsonl'
    samples = [json.loads(line) for line in journal.read_text().splitlines()] if journal.exists() else []
    print(*compare(samples),sep='\n')
    recent = collections.defaultdict(list)
    for item in sorted(supervisor.glob('*.closed.json')):
        prior = json.loads(item.read_text())
        for name, seconds in prior.get('review',{}).get('checks',{}).items():
            if type(seconds) in (float,int) and seconds >= 0:
                recent[name].append((seconds,0))
        if prior.get('review',{}).get('follow_up') and not prior.get('resolved'):
            print('Review outstanding follow-up in',item.name)
    if phase=='plan':
        runpy.run_path(str(ROOT/'scripts/dev/preflight.py'))['inspect']()
        print(*baseline(recent),sep='\n')
        print('Challenge the need, permissions, simpler alternative and measured baseline.')
        return
    record = json.loads(path.read_text())
    if 'edit' in record['scope']:
        try:
            directory = runpy.run_path(str(ROOT/'scripts/dev/adp.py'))['home']()
            runpy.run_path(str(ROOT/'scripts/dev/evidence.py'))['assess'](
                directory, record, head, phase)
        except (ValueError, KeyError, TypeError, OSError):
            sys.exit('Incomplete approval or acceptance. Inspect the private ledger.')
    print(blockers(record.get('review', {})), 'documented blockers')
    try:
        print(decisions(record.get('review',{})))
    except ValueError as error:
        sys.exit(str(error))
    changed, local_changes = changes(ROOT,record['base'],head)
    print(len(changed),'committed changes and',len(local_changes),'local tracked changes')
    if phase=='work':
        changed += local_changes
    if any(f.startswith('web/') for f in changed) and not any(f.startswith('docs/design/') for f in changed):
        print('Check design evidence before any interface change.')
    if any(f.startswith('database/') for f in changed):
        print('Review migration compatibility and recovery before switching.')
    if any(f.startswith(('docker/','scripts/dev/forge')) for f in changed):
        print('Check runtime reuse, long-running processes, outage and rollback.')
    print(*findings(outcomes(local/'checks',head)),sep='\n')
    if phase=='work':
        return
    if phase == "close" and set(record.get("scope", [])) == {"verify"}:
        sp.run([sys.executable,"-IB","scripts/dev/authority.py","verify"],cwd=ROOT,check=True)
        print("Test-only review. Inspect results and record the verdict separately.")
        return
    if record.get('verified')!=head:
        sys.exit('This revision has no acceptance record.')
    sp.run([sys.executable,'-IB','scripts/dev/authority.py',release_action(phase)],cwd=ROOT,check=True)
    if phase in ('close','suspend'):
        review=record['review']
        low,high=review['minutes']
        elapsed=(time.time()-review['started'])/60
        estimate = str(low) if low == high else f'{low}–{high}'
        print(f'Elapsed {elapsed:.1f} min vs {estimate}.',
              'Recalibrate the next comparable plan.' if not low<=elapsed<=high else 'Within estimate.')
        if review.get('follow_up'):
            print('Carry unresolved improvements forward before archiving.')


if __name__=='__main__':
    if len(sys.argv)!=2 or sys.argv[1] not in ('plan','work','release','close','suspend'):
        sys.exit('Usage: review.py plan|work|release|close|suspend')
    main(sys.argv[1])
