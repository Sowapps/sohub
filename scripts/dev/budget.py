#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Check at a plan boundary. Only explicit alert/report modes can post to the confirmed mobile conversation."""
import argparse
from datetime import datetime, timezone, timedelta
import fcntl
import json
import os
from pathlib import Path
import re
import runpy
import subprocess as sp
import sys
import uuid

ROOT = Path(__file__).resolve().parents[2]
DEV = ROOT/'scripts/dev'
EFFORT = runpy.run_path(str(DEV/'effort.py'))
LABELS = {'calls':'appels', 'fresh':'entrées hors cache', 'output':'tokens générés', 'cached':'entrées en cache'}
CLOCK = r'(?:[01]\d|2[0-3]):[0-5]\d'


def settings(record):
    budget = record['review']['budget']
    if (not {'calls','fresh','output','percent'} <= set(budget) <= set(LABELS) | {'percent','contact'}
            or any(type(value) is not int or value < 1 for k,value in budget.items() if k != 'contact')
            or budget['percent'] > 100):
        raise ValueError()
    return budget


def crossed(counts, budget):
    return [k for k in LABELS if k in budget and counts[k]*100 >= budget[k]*budget['percent']]


def number(value):
    return f'{value:,}'.replace(',', ' ')


def message(report, budget, action, eta=None, active=None):
    counts = report['total']
    high = crossed(counts, budget)
    if action == 'alert' and not high:
        return None
    alert = action == 'alert'
    title = 'Seuil de consommation atteint' if alert else 'Bilan de consommation'
    lines = [f"**{report['plan']} · {title}**"]
    if report['gaps']:
        lines.append("Valeurs observées uniquement.")
    for field in high if alert else LABELS:
        target = ' / '+number(budget[field]) if field in budget else ''
        measured = number(counts[field]) if counts[field] or not report['gaps'] else "inconnu"
        lines.append(f"- {LABELS[field].capitalize()} — {measured}{target}")
    if report['gaps']:
        if report['gaps'] == ['Claude helper call count unavailable']:
            lines.append("Les tokens de Claude sont inclus. Son nombre d’appels est inconnu.")
        else:
            lines.append("Relevé partiel. Les données manquantes restent inconnues.")
    if action == 'preview':
        lines.append("Seuil atteint — "+(', '.join(high) if high else 'aucun'))
    if alert:
        lines.append("Alerte à "+str(budget['percent'])+" % du budget du plan.")
    if action in ('alert','report'):
        if (type(active) is not int or active < 0 or not isinstance(eta,str)
                or not re.fullmatch(CLOCK+'(?:–'+CLOCK+')?',eta)):
            raise ValueError()
        suffix = 's' if active > 1 else ''
        lines.append(f"Fin estimée {eta.replace(':', ' h ')} · {active} mission{suffix} déléguée{suffix} active{suffix}.")
        lines.append("**Suite —** Je réduis les lectures et vérifications répétées en conservant la recette."
                     if alert else "**Suite —** Je termine les vérifications de clôture et transmets le résultat.")
    return '\n'.join(lines)


def authorize(root, record):
    # A supervisor clone may measure a fixture but cannot own a second notice ledger.
    base = sp.check_output(['git','config','--local','--get','sohub.supervisorRoot'],cwd=root,text=True).strip()
    if base != str(root) or EFFORT['record_for'](root) != record:
        raise ValueError()
    sp.run([sys.executable,'-IB','scripts/dev/authority.py','mobile'],cwd=root,
           check=True,capture_output=True,timeout=20)


def publish(root, record, text, kind, call, gate=authorize):
    if (kind not in ('alert','report') or not text or 'mobile' not in record['scope']
            or record['approval'] != 'GO' or not EFFORT['KEY'].fullmatch(record['plan'])):
        raise ValueError()
    contact = EFFORT['identity'](settings(record)['contact'])
    gate(root, record)
    answer = call('sohub_status', {})
    status = answer['content'][0]['text'].splitlines()
    if (answer['isError'] or 'Paired contact: '+contact not in status
            or not any(line.endswith('Separate update routing confirmed.') for line in status)):
        raise ValueError()
    directory = root/'local/supervisor/notices'
    if directory.resolve()!=directory:
        raise ValueError()
    directory.mkdir(mode=0o700,exist_ok=True)
    if directory.stat().st_uid != os.getuid() or directory.stat().st_mode & 0o077:
        raise ValueError()
    name = record['plan']+'-'+kind
    claim = directory/(name+'.json')
    request = str(uuid.uuid4())
    until = (datetime.now(timezone.utc)+timedelta(minutes=4)).strftime('%Y-%m-%dT%H:%M:%SZ')
    gate(root, record)
    try:
        # Reserve before dispatch. Neither timeout, process loss nor a second
        # window can initiate another write under a different request ID.
        fd = os.open(claim, os.O_CREAT|os.O_EXCL|os.O_WRONLY, 0o600)
    except FileExistsError:
        return 'Already reserved. Check the original receipt.'
    with os.fdopen(fd,'w') as stream:
        json.dump({'request':request,'until':until},stream)
        stream.flush()
        os.fsync(stream.fileno())
    # Closure and handover use the same lock. Recheck after the reservation
    # is durable and hold the lock through the bounded local MCP dispatch.
    lock = root/'local/supervisor/handover.lock'
    with os.fdopen(os.open(lock, os.O_RDWR | os.O_CREAT | os.O_NOFOLLOW, 0o600),'r+b') as handle:
        fcntl.flock(handle,fcntl.LOCK_EX)
        gate(root, record)
        answer = call('sohub_post',dict(contact=contact,request=request,expires_at=until,message=text))
        ok = not answer['isError']
        with (directory/(name+'.result')).open('x') as out:
            out.write('accepted' if ok else 'unconfirmed')
    if not ok:
        raise ValueError()
    return 'Accepted by SoHub. Phone receipt is separate.'


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action',choices=['preview','alert','report'],nargs='?',default='preview')
    parser.add_argument('--eta',help='Estimated end, HH:MM or HH:MM–HH:MM')
    parser.add_argument('--active',type=int,help='Current count of active assignments')
    args = parser.parse_args()
    os.umask(0o077)
    record = EFFORT['record_for'](ROOT)
    budget = settings(record)
    report = EFFORT['collect'](ROOT,record,record['review']['started'],datetime.now().timestamp())
    if report['gaps']:
        print('Partial counters:', ', '.join(report['gaps']))
    text = message(report,budget,args.action,args.eta,args.active)
    if not text:
        print('No observed threshold crossed. Nothing sent.')
    elif args.action=='preview':
        print(text)
    else:
        bridge = runpy.run_path(str(DEV/'sohub-mcp.py'))
        print(publish(ROOT,record,text,args.action,bridge['call']))


if __name__ == '__main__':
    try:
        main()
    except (OSError, KeyError, TypeError, IndexError, AttributeError, ValueError, sp.SubprocessError):
        raise SystemExit('Unavailable or unconfirmed. Verify private scope, route, counters and receipt before any further action.')
