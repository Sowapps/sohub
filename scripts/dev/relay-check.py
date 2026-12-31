#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Read-only diagnostics of selected managed relays. No changes, signals or prompts.

Only fixed codes, booleans, durations and the chosen profile name are printed. Any doubt refuses the reload.
"""
import json
import os
import re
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
SUPERVISING = (b'_serve', b'_follow', b'_watch', b'_upgrade', b'_completed')
USAGE = 'Usage: python3 -IB scripts/dev/relay-check.py NAME [--json] or --batch NAME [NAME ...] [--json]'


def local_events(path):
    """Fixed diagnostic codes from one bounded private read. No message bodies."""
    fd = os.open(path, os.O_RDONLY | os.O_NONBLOCK | os.O_NOFOLLOW)
    with os.fdopen(fd, 'rb') as stream:
        info = os.fstat(fd)
        if not stat.S_ISREG(info.st_mode) or info.st_uid != os.getuid() or info.st_mode & 0o077:
            return None
        stream.seek(max(0, info.st_size - 32768))
        lines = stream.read(32768).split(b'\n')
        events = {}
        for line in lines[int(info.st_size > 32768):-1]:
            found = re.fullmatch(rb'Terminal renderer (timeout|renderer|input|output|start|pipes|unknown|ready) retry=(?:0|2|5|15|60)', line)
            if found:
                events['renderer'] = found[1].decode('ascii')
            found = re.fullmatch(rb'Local binding probe (recovered|changed|unavailable)\.', line)
            if found:
                events['binding'] = found[1].decode('ascii')
            if line == b'Local supervisor probe recovered.':
                events['supervisor'] = 'recovered'
            elif line == b'Target changed, expired or no longer available.':
                events['supervisor'] = 'changed'
            elif line == b'Unable to verify target after three checks.':
                events['supervisor'] = 'unavailable'
        return events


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


def inherited(pid, owner, cfg, ledger, written, since):
    """Match the live command and three inherited resources without reading their content."""
    child = PROC / str(pid)
    args = (child / 'cmdline').read_bytes().decode().strip('\0').split('\0')
    expected = [cfg['client'], cfg['binary'], cfg['socket'], cfg['pane'], cfg['log'], str(ledger), cfg['label']]
    if args[-9] != 'scripts/link.php' or args[-8:-1] != expected:
        return False
    import calendar
    original = calendar.timegm(time.strptime(args[-1], '%Y-%m-%dT%H:%M:%SZ'))
    delta = cfg['until'] - original
    # Renewals extend by eight hours and rewrite the profile with a one-day lifetime.
    if delta < 0 or delta % 28800 or written is None:
        return False
    if written > since + 2 and abs(cfg['until'] - written - 86400) > 3:
        return False
    keys = ('LEASE', 'TURNS', 'RECOVERY')
    wanted = {'SOHUB_SESSION_SERVER', 'SOHUB_SESSION_PROJECT', 'SOHUB_CODEX_BASH_CHILD'}
    wanted.update('SOHUB_' + key + '_FD' for key in keys)
    env = {}
    for pair in (child / 'environ').read_bytes().split(b'\0'):
        key, _, value = pair.partition(b'=')
        if os.fsdecode(key) in wanted:
            env[os.fsdecode(key)] = os.fsdecode(value)
    if (env['SOHUB_SESSION_SERVER'] != cfg['server'] or env['SOHUB_SESSION_PROJECT'] != cfg['project']
            or (env.get('SOHUB_CODEX_BASH_CHILD') == '1') != cfg['bash_child']):
        return False
    handles = set()
    for key in keys:
        number = env['SOHUB_' + key + '_FD']
        if not number.isdigit() or int(number) < 3:
            return False
        fd = child / 'fd' / number
        info = fd.stat()
        allowed = stat.S_ISREG if key == 'TURNS' else stat.S_ISFIFO
        if not allowed(info.st_mode) or info.st_uid != os.getuid():
            return False
        if not any(other.exists() and other.samefile(fd) for other in (PROC / str(owner) / 'fd').iterdir()):
            return False
        handles.add((info.st_dev, info.st_ino))
    return len(handles) == 3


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
                  supervisor=dict(verified=None, age_seconds=None, outdated=None, inherited=False),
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
    events = attempt(lambda: local_events(directory / 'link.log')) or {}
    for kind in ('renderer','binding','supervisor'):
        report['last_'+kind+'_event'] = events.get(kind)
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
            parent['inherited'] = attempt(lambda: inherited(pid, owner, cfg, ledger, written, since)) is True
            need(parent['inherited'] or written is not None and written <= since, 'profile_written_after_supervisor_start')
        need(parent['outdated'] is not None, 'supervisor_code_unknown')
        need(parent['inherited'] or parent['outdated'] is not True, 'supervisor_outdated')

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
    for kind in ('renderer','binding','supervisor'):
        if report.get('last_'+kind+'_event'):
            lines.append('last '+kind+' event: ' + report['last_'+kind+'_event'])
    if report['reasons']:
        lines.append('reasons: ' + ', '.join(report['reasons']))
    return '\n'.join(lines)


def main(args):
    """Exit 0 when a reload is ready, 1 when it is refused, 2 on a wrong command."""
    batch = args[:1] == ['--batch']
    names = [item for item in args[int(batch):] if item != '--json']
    if (not 1 <= len(names) <= (12 if batch else 1) or len(set(names)) != len(names)
            or args.count('--json') > 1 or not all(G['NAME'].fullmatch(name) for name in names)):
        print(USAGE, file=sys.stderr)
        return 2
    reports = [inspect(name) for name in names]
    if '--json' in args:
        print(json.dumps(reports if batch else reports[0]))
    else:
        print(*(text(report) for report in reports), sep='\n')
    return 0 if all(report['ready_for_reload'] for report in reports) else 1


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))
