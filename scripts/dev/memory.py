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
        seen.add(item['key'])
        rows.append(item)
        previous = digest(line)
    return rows


def capture(directory, record, item):
    validate(item)
    path = journal(directory,record)
    for existing in history(directory,record):
        if existing['key'] == item['key']:
            if existing != item:
                raise ValueError('Use a new key and cite the superseded decision')
            return
    previous = digest(LEDGER['read'](path).splitlines()[-1]) if path.exists() else record['baseline']
    event = dict(previous=previous, at=datetime.now(timezone.utc).isoformat(), item=item)
    with os.fdopen(os.open(path,os.O_APPEND|os.O_WRONLY|os.O_CREAT|os.O_NOFOLLOW,0o600),'ab') as out:
        out.write(json.dumps(event,ensure_ascii=False).encode()+b'\n')
        out.flush()
        os.fsync(out.fileno())


def gaps(root, rows):
    retired = {row['replaces'] for row in rows}
    for item in rows:
        path = root/item['record']
        if item['key'] not in retired and (path.resolve()!=path or not path.is_file()
                                           or item['anchor'] not in path.read_text()):
            yield item['key']


def check(root, directory, record):
    rows = history(directory, record)
    if not rows or list(gaps(root,rows)):
        raise ValueError('No decisions or unresolved source. Run memory.py resume.')
    seal = record['review'].get('decision_digest')
    if not seal or seal != digest(LEDGER['read'](journal(directory,record))):
        raise ValueError('Reconcile the current decision log with the review')


def report(root, directory, record):
    scope = LEDGER['baseline'](directory,record)
    rows = history(directory,record)
    missing = set(gaps(root,rows))
    print(record['plan'],scope['card']['title'],record['version'])
    for item in rows:
        print('GAP' if item['key'] in missing else 'Recorded',item['key'],item['origin'],
              item['decision'],'replaces',item['replaces'],item['record'])
    if not rows:
        print('GAP missing intake')
    return bool(missing or not rows)


def main(args):
    directory = POLICY['home']()
    # Each isolated copy resolves the same primary journal and handover lock.
    primary = runpy.run_path(str(directory.parents[1]/'scripts/dev/adp.py'))
    with primary['locked'](directory):
        record = json.loads(LEDGER['read'](directory/'active.json'))
        POLICY['require_owner'](record)
        if 'edit' not in record['scope']:
            raise ValueError()
        LEDGER['baseline'](directory,record)
        if args == ['capture']:
            capture(directory,record,json.load(sys.stdin, object_pairs_hook=LEDGER['unique']))
        elif args == ['resume']:
            incomplete = report(ROOT,directory,record)
            LEDGER['assess'](directory,record,sp.check_output(['git','rev-parse','HEAD'],cwd=ROOT,text=True).strip(),'work')
            if incomplete:
                raise SystemExit(1)
            print('Review digest',digest(LEDGER['read'](journal(directory,record))))
        else:
            raise SystemExit('Expected capture or resume')


if __name__ == '__main__':
    try:
        main(sys.argv[1:])
    except (OSError,ValueError,TypeError,KeyError,AttributeError):
        sys.exit('Check holder, decision fields and ledger integrity.')
