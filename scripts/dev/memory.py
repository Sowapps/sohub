# @author Florent HAZARD <f.hazard@sowapps.com>
"""Resume approved work from local facts and tracked decisions. No transport or effects."""
from datetime import datetime, timezone
import hashlib
import json
import os
from pathlib import Path
import re
import runpy
import sys
import subprocess as sp

ROOT = Path(__file__).resolve().parents[2]
POLICY = runpy.run_path(str(ROOT/'scripts/dev/adp.py'))
LEDGER = runpy.run_path(str(ROOT/'scripts/dev/evidence.py'))
KEY = re.compile('[a-z][a-z0-9-]{1,63}')
FIELDS = {'key','origin','source','decision','replaces','record','anchor'}


def validate(item):
    if (set(item) != FIELDS or not all(isinstance(v,str) and v.strip() for v in item.values())
            or not KEY.fullmatch(item['key'])
            or item['origin'] not in ('operator','implementation','interpretation','proposal','observation')
            or not re.fullmatch(r'(?:docs|notes)/[a-zA-Z0-9/_-]+\.md',item['record'])
            or len(item['anchor']) < 12):
        raise ValueError('Incomplete decision')


def journal(directory, record):
    return LEDGER['location'](directory,record['plan'],'decisions.jsonl')


def digest(raw):
    return hashlib.sha256(raw).hexdigest()


def check_replacement(item, rows):
    active = {r['key']:r for r in rows}
    previous = item['replaces']
    if item['key'] == 'none':
        raise ValueError('Reserved key')
    if previous == 'none':
        return
    if (previous not in active or previous in {r['replaces'] for r in rows}
            or item['origin'] in ('proposal','observation','interpretation')
            or active[previous]['origin'] == 'operator' and item['origin'] != 'operator'):
        raise ValueError('Missing active predecessor or replacement authority')


def history(directory, record):
    path = journal(directory,record)
    if not os.path.lexists(path):
        return []
    raw = LEDGER['read'](path)
    if not raw.endswith(b'\n'):
        raise ValueError('Incomplete decision log')
    rows, seen, previous = [], set(), record['baseline']
    for line in raw.splitlines():
        event = json.loads(line,object_pairs_hook=LEDGER['unique'])
        item = event['item']
        validate(item)
        if item['key'] in seen or event['previous'] != previous:
            raise ValueError('Decision sequence changed')
        check_replacement(item,rows)
        seen.add(item['key'])
        rows.append(item)
        previous = digest(line)
    return rows


def capture(directory, record, item):
    validate(item)
    path = journal(directory,record)
    rows = history(directory,record)
    for existing in rows:
        if existing['key'] == item['key']:
            if existing != item:
                raise ValueError('Use a new key and cite the superseded decision')
            return
    check_replacement(item,rows)
    previous = digest(LEDGER['read'](path).splitlines()[-1]) if path.exists() else record['baseline']
    event = dict(previous=previous, at=datetime.now(timezone.utc).isoformat(), item=item)
    with os.fdopen(os.open(path,os.O_APPEND|os.O_WRONLY|os.O_CREAT|os.O_NOFOLLOW,0o600),'ab') as out:
        out.write(json.dumps(event,ensure_ascii=False).encode()+b'\n')
        out.flush()
        os.fsync(out.fileno())


def precise_reference(text, anchor):
    """A heading shared by many requests cannot identify the retained clause."""
    clause = anchor.strip()
    return (len(clause) >= 12 and text.count(clause) == 1
            and any(clause in line and not line.lstrip().startswith('#')
                    for line in text.splitlines()))


def gaps(root, rows, revision=None):
    retired = {row['replaces'] for row in rows}
    for item in rows:
        path = root/item['record']
        if item['key'] in retired:
            continue
        if (path.resolve()!=path or not path.is_file()
                or not precise_reference(path.read_text(),item['anchor'])):
            yield item['key']
        elif revision:
            blob = sp.run(['git','show',revision+':'+item['record']],cwd=root,capture_output=True)
            if blob.returncode or blob.stdout != path.read_bytes():
                yield item['key']


def check(root, directory, record, revision):
    rows = history(directory, record)
    if not rows or list(gaps(root,rows,revision)):
        raise ValueError('No decisions or unresolved source. Run memory.py resume.')
    seal = record['review'].get('decision_digest')
    if not seal or seal != digest(LEDGER['read'](journal(directory,record))):
        raise ValueError('Reconcile the current decision log with the review')


def report(root, directory, record):
    scope = LEDGER['baseline'](directory,record)
    rows = history(directory,record)
    missing = set(gaps(root,rows))
    print(record['plan'],scope['card']['title'],record['version'])
    if (directory/(record['plan']+'.alarm')).exists():
        print('ALERT recorded. Inspect the last progress marker and prior receipt before resuming.')
    retired = {row['replaces'] for row in rows}
    for item in rows:
        state = 'Superseded' if item['key'] in retired else 'Recorded'
        print('GAP' if item['key'] in missing else state,item['key'],item['origin'],item['source'],
              item['decision'],'replaces',item['replaces'],item['record'])
    if not rows:
        print('GAP missing intake')
    return bool(missing or not rows)


def previous_intake(root, directory):
    """Report leads, never authorize resumption or reconcile a prior GO."""
    found = False
    for path in sorted(directory.glob('*.decisions.jsonl')):
        plan = path.name.removesuffix('.decisions.jsonl')
        states = [p for p in ('suspended','closed','superseded')
                  if (directory/f'{plan}.{p}.json').exists()]
        if not states:
            print('UNRESOLVED journal', plan)
            continue
        try:
            record = json.loads(LEDGER['read'](directory/f'{plan}.{states[0]}.json'),
                                object_pairs_hook=LEDGER['unique'])
            if len(states)!=1 or record['plan']!=plan:
                raise ValueError('Ambiguous archive')
            LEDGER['baseline'](directory,record)
            rows = history(directory,record)
            if not rows:
                raise ValueError('Missing intake')
            missing = set(gaps(root,rows))
            found = True
            print(plan,states[0],len(rows),'decisions',len(missing),'references to review')
            for key in sorted(missing):
                print('REVIEW',plan,key)
        except (OSError,ValueError,TypeError,KeyError,AttributeError):
            print('UNRESOLVED archive',plan)
    if not found:
        print('No verified archive. Check the handover and the release register.')
    print('Read only. Compare with operator messages and outstanding target entries.')


def brief(root, directory, record, expected=None):
    """Project the verified ledgers without replaying conversation or changing authority."""
    def git(*args):
        return sp.check_output(['git', *args], cwd=root, text=True).strip()
    head = git('rev-parse','HEAD')
    rows = history(directory, record)
    if not rows or git('status','--porcelain') or list(gaps(root,rows,head)):
        raise ValueError('Review the working tree or unresolved decisions')
    status = LEDGER['assess'](directory,record,head,'brief')
    data = dict(plan=record['plan'], revision=head, baseline=record['baseline'],
                holder=record['holder'], decisions=digest(LEDGER['read'](journal(directory,record))),
                alarm=(directory/(record['plan']+'.alarm')).exists(), **status)
    data['records'] = sorted({item['record'] for item in rows})
    data['seal'] = digest(json.dumps(data, sort_keys=True).encode())
    if expected is not None and data['seal'] != expected:
        raise ValueError('Checkpoint changed')
    if git('rev-parse','HEAD') != head or git('status','--porcelain'):
        raise ValueError('Working tree changed')
    return data


def main(args):
    directory = POLICY['home']()
    # Each isolated copy resolves the same primary journal and handover lock.
    primary = runpy.run_path(str(directory.parents[1]/'scripts/dev/adp.py'))
    with primary['locked'](directory):
        if args == ['resume'] and not os.path.lexists(directory/'active.json'):
            primary['caller'](directory,primary['holder'](directory))
            previous_intake(ROOT,directory)
            return
        record = json.loads(LEDGER['read'](directory/'active.json'))
        POLICY['require_owner'](record)
        if 'edit' not in record['scope']:
            raise ValueError()
        LEDGER['baseline'](directory,record)
        if args[:1] == ['brief'] and len(args) in (1,2):
            print(json.dumps(brief(ROOT,directory,record,*args[1:]),sort_keys=True))
        elif args == ['capture']:
            capture(directory,record,json.load(sys.stdin, object_pairs_hook=LEDGER['unique']))
        elif args == ['resume']:
            incomplete = report(ROOT,directory,record)
            LEDGER['assess'](directory,record,sp.check_output(['git','rev-parse','HEAD'],cwd=ROOT,text=True).strip(),'work')
            if incomplete:
                raise SystemExit(1)
            print('Review digest',digest(LEDGER['read'](journal(directory,record))))
        else:
            raise SystemExit('Expected capture, brief or resume')


if __name__ == '__main__':
    try:
        main(sys.argv[1:])
    except (OSError,ValueError,TypeError,KeyError,AttributeError):
        sys.exit('Check holder, decision fields and ledger integrity.')
