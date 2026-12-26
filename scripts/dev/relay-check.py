#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Read-only diagnostic of one managed relay. It changes nothing, sends no signal and never prompts.

Only fixed codes, booleans, durations and the chosen profile name are printed. Any doubt refuses the reload.
"""
import json
import os
from pathlib import Path
import runpy
import stat
import sys
import time

links = runpy.run_path(str(Path(__file__).resolve().with_name('links.py')))
# The globals shared by the functions of links.py.
G = links['serve'].__globals__

PROC = Path('/proc')
RUNTIME = Path('/run/user')
# A reload waits up to a minute, and the supervisor then refuses a deadline within another minute.
MARGIN = 180
SUPERVISING = (b'_serve', b'_watch', b'_upgrade', b'_completed')
USAGE = 'Usage: python3 -IB scripts/dev/relay-check.py NAME [--json]'


def attempt(call):
    """The value of a check, or None when it cannot be established. Error texts may hold paths, so they are dropped."""
    try:
        return call()
    except Exception:
        return None


def supervisor(name, pid):
    """The process id of the managed supervisor that is the parent of this relay."""
    parent = int(G['proc'](pid)[3])
    item = PROC / str(parent)
    args = (item / 'cmdline').read_bytes().split(b'\0')
    script = os.fsencode(G['ROOT'] / 'scripts/dev/links.py')
    position = args.index(script)
    if (item.stat().st_uid != os.getuid() or args[position + 1] not in SUPERVISING
            or args[position + 2] != name.encode()):
        raise ValueError('Not a managed supervisor')
    return parent


def supervisor_outdated(started):
    return max((G['ROOT'] / 'scripts/dev' / item).stat().st_mtime for item in ('links.py', 'driver.py')) > started


def publisher(ledger):
    """The single publisher socket of the ledger, and whether it listens."""
    G['owned'](ledger, stat.S_ISDIR)
    endpoint, = ledger.glob('*.sock')
    info = endpoint.lstat()
    if not stat.S_ISSOCK(info.st_mode) or info.st_uid != os.getuid():
        raise ValueError('Private socket required')
    return str(endpoint) in G['listening']()


def submissions(ledger):
    """The same rule as a reload. Anything that is not a plain file leaves the answer unknown."""
    G['owned'](ledger, stat.S_ISDIR)
    busy = False
    for item in ledger.iterdir():
        if item.name.endswith('.sock'):
            continue
        if not stat.S_ISREG(item.lstat().st_mode):
            raise ValueError('Unexpected ledger entry')
        busy = G['typing'](item) or busy
    return 'recent' if busy else 'idle'


def recovery_frame(name):
    """Presence only. The frame holds credentials and is never opened."""
    try:
        info = (RUNTIME / str(os.getuid()) / 'sohub-links' / name / 'frame').lstat()
    except FileNotFoundError:
        return False
    return stat.S_ISREG(info.st_mode)


def verified(cfg):
    G['identity'](cfg)
    return True


def unbound(name, cfg):
    G['exclusive'](name, cfg, recovering=True)
    return True


def inspect(name):
    now = time.time()
    reasons = []
    report = dict(schema=1, profile=name, health='unknown', ready_for_reload=False, reasons=reasons, controller=None,
                  relay=dict(present=None, age_seconds=None, outdated=None),
                  supervisor=dict(verified=None, age_seconds=None, outdated=None),
                  pairing=dict(client_verified=None, publisher_listening=None, remaining_seconds=None,
                               recovery_frame=None),
                  submissions=None)

    def need(condition, code):
        if not condition:
            reasons.append(code)

    directory = attempt(lambda: G['profile_dir'](name))
    cfg = attempt(lambda: G['load'](name, expiry=False))
    if directory is None or cfg is None:
        reasons.append('profile_unreadable')
        return report

    controller = report['controller'] = attempt(lambda: G['state'](name))
    need(controller == 'registered', 'controller_unknown' if controller is None else 'not_registered')

    pairing = report['pairing']
    remaining = pairing['remaining_seconds'] = int(cfg['until'] - now)
    need(remaining > MARGIN, 'deadline_too_close')
    need(attempt(lambda: G['load'](name)) == cfg, 'profile_refused_for_recovery')
    pairing['client_verified'] = bool(attempt(lambda: verified(cfg)))
    need(pairing['client_verified'], 'client_unverified')
    need(attempt(lambda: unbound(name, cfg)), 'binding_conflict_or_unknown')

    ledger = directory / 'ledger'
    pairing['publisher_listening'] = attempt(lambda: publisher(ledger))
    need(pairing['publisher_listening'], 'publisher_unavailable')
    pairing['recovery_frame'] = attempt(lambda: recovery_frame(name))

    relay, parent = report['relay'], report['supervisor']
    pid = attempt(lambda: G['relay'](name))
    relay['present'] = pid is not None
    need(relay['present'], 'relay_not_unique_or_missing')
    owner = None
    if pid is not None:
        started = attempt(lambda: G['relay_age'](pid))
        if started is not None:
            relay['age_seconds'] = max(0, int(now - started))
            relay['outdated'] = attempt(lambda: G['outdated'](started, G['ROOT']))
        need(relay['outdated'] is not None, 'relay_code_unknown')
        owner = attempt(lambda: supervisor(name, pid))
    parent['verified'] = owner is not None
    need(parent['verified'], 'supervisor_unverified')
    if owner is not None:
        since = attempt(lambda: G['relay_age'](owner))
        if since is not None:
            parent['age_seconds'] = max(0, int(now - since))
            parent['outdated'] = attempt(lambda: supervisor_outdated(since))
            # The supervisor ends the pairing when the profile differs from the one it holds.
            written = attempt(lambda: (directory / 'config.json').lstat().st_mtime)
            need(written is not None and written <= since, 'profile_written_after_supervisor_start')
        need(parent['outdated'] is not None, 'supervisor_code_unknown')
        need(parent['outdated'] is not True, 'supervisor_outdated')

    report['submissions'] = attempt(lambda: submissions(ledger))
    need(report['submissions'] == 'idle',
         'submission_recent' if report['submissions'] == 'recent' else 'submissions_unknown')
    if pid is not None:
        need(attempt(lambda: G['relay'](name)) == pid, 'relay_changed_during_check')

    if controller == 'stopped':
        report['health'] = 'stopped'
    elif controller is not None:
        healthy = (controller == 'registered' and remaining > 0 and pairing['client_verified']
                   and pairing['publisher_listening'] and relay['present'] and parent['verified'])
        report['health'] = 'healthy' if healthy else 'degraded'
    report['ready_for_reload'] = not reasons
    return report


def text(report):
    def code(value):
        return {True: 'outdated', False: 'current', None: 'unknown'}[value]

    remaining = report['pairing']['remaining_seconds']
    lines = ['%s: %s, reload %s' % (report['profile'], report['health'],
                                    'ready' if report['ready_for_reload'] else 'NOT ready'),
             'code: relay %s, supervisor %s' % (code(report['relay']['outdated']),
                                                code(report['supervisor']['outdated'])),
             'deadline: ' + ('unknown' if remaining is None else
                             'passed' if remaining <= 0 else '%d min left' % (remaining // 60))]
    if report['reasons']:
        lines.append('reasons: ' + ', '.join(report['reasons']))
    return '\n'.join(lines)


def main(args):
    """Exit 0 when a reload is ready, 1 when it is refused, 2 on a wrong command."""
    names = [item for item in args if item != '--json']
    if len(names) != 1 or len(args) - len(names) > 1 or not G['NAME'].fullmatch(names[0]):
        print(USAGE, file=sys.stderr)
        return 2
    report = inspect(names[0])
    print(json.dumps(report) if '--json' in args else text(report))
    return 0 if report['ready_for_reload'] else 1


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))
