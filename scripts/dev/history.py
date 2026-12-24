#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Prove legacy Forge pairings from exact native receipts without exporting transcript contents."""
from collections import Counter
import hashlib
import json
from pathlib import Path
import re
import runpy
import subprocess as sp
import sys

LINK = runpy.run_path(str(Path(__file__).with_name('forge-link.py')))
CHECKS = LINK['CHECKS']


def markers(log, thread):
    counts = Counter()
    with log.open('rb') as lines:
        for raw in lines:
            if b": '[SoHub " not in raw or b'"item_completed"' not in raw or not raw.endswith(b'\n'):
                continue
            row = json.loads(raw)
            event = row.get('payload', {})
            item = event.get('item', {})
            if (row.get('type') != 'event_msg' or event.get('type') != 'item_completed'
                    or event.get('thread_id') != thread or item.get('type') != 'UserMessage'):
                continue
            for part in item.get('content', []):
                match = re.match(r"^: '\[SoHub ([0-9a-f-]{36})\] ", part.get('text', ''))
                if match and part.get('type') == 'text':
                    counts[match[1]] += 1
    return [message for message, count in counts.items() if count == 1]


def main(action, expected):
    if action not in ('check','apply') or not expected.isdecimal():
        raise ValueError()
    if action == 'apply':
        for scope in ('history','deploy'):
            sp.run([sys.executable,'-IB','scripts/dev/authority.py',scope], check=True)
    identity = CHECKS['check_target']()
    values = CHECKS['binding']()
    ledger = LINK['PRIVATE']/'ledger'
    current = LINK['current_pair'](ledger)
    log = Path(values[3])
    thread = log.stem[-36:]
    pairs = {}
    for message in markers(log, thread):
        try:
            row = LINK['transmission'](ledger, message)
        except ValueError:
            continue
        pairs[row['contact'],row['instance']] = {k:row[k] for k in ('contact','instance','message','attempt')}
    active = pairs.pop(current)
    if (not LINK['active']() or identity != CHECKS['check_target']() or CHECKS['binding']() != values
            or LINK['current_pair'](ledger) != current):
        raise ValueError()
    pin = dict(actor=values[4], organization=values[5], expected=int(expected), active=active,
               prior=list(pairs.values()), thread=hashlib.sha256(('sohub.thread.v1/codex/'+thread).encode()).hexdigest())
    compose, env, _ = LINK['runtime'](values[-1])
    sp.run([*compose,'php','scripts/history.php',action],env=env,check=True,timeout=12,
           input=json.dumps(pin).encode()+b'\n')


if __name__ == '__main__':
    try:
        main(*sys.argv[1:])
    except (OSError,ValueError,TypeError,KeyError,sp.SubprocessError):
        sys.exit('History check failed. Verify the pinned link and expected count.')
