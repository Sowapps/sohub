#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Read Claude and Codex capacity on the Forge, independently of any agent session.

  quota.py wait CLIENT PLAN  hold this approved job until the exhausted provider recovers once
  quota.py once     read both providers and record the result
  quota.py start    keep reading every ten minutes in a private background terminal
  quota.py status   tell whether the background reader runs, then show the last values
  quota.py stop     stop the background reader

Read only at the providers. Never buys, resets or prints an account identity.
"""
import datetime
import json
import os
from pathlib import Path
import runpy
import select
import subprocess as sp
import sys
import tempfile
import time
import uuid

ROOT = Path(__file__).resolve().parents[2]
SOCKET = ROOT/'local/forge/quota.sock'
MUX = ['tmux', '-S', str(SOCKET), '-f', '/dev/null']
SESSION = 'sohub-quota'
EVERY = 600
ACCOUNT = 'forge'


def reading(provider, windows, resets=None):
    windows = [w for w in windows if w is not None]
    if not windows:
        raise ValueError('No window')
    return dict(provider=provider, account=ACCOUNT, observed=int(time.time()), windows=windows, resets=resets)


def window(minutes, used, renews):
    if type(used) not in (int, float) or not 0 <= used <= 100 or type(minutes) is not int:
        raise ValueError('Unknown capacity')
    return dict(minutes=minutes, used=used, renews=renews)


def claude_reading(limits):
    found = []
    for key, minutes in (('five_hour', 300), ('seven_day', 10080)):
        data = limits.get(key)
        if data is None:
            continue
        renews = data.get('resets_at')
        found.append(window(minutes, data.get('utilization'),
                            int(datetime.datetime.fromisoformat(renews).timestamp()) if renews else None))
    return reading('claude', found)


def codex_reading(result):
    limits = result['rateLimits']
    found = [window(m['windowDurationMins'], m['usedPercent'], m.get('resetsAt'))
             for m in (limits.get('primary'), limits.get('secondary')) if m]
    count = (result.get('rateLimitResetCredits') or {}).get('availableCount')
    return reading('codex', found, count if type(count) is int else None)


def read_claude():
    helper = runpy.run_path(str(ROOT/'scripts/dev/claude.py'))
    controls = [dict(type='control_request', request_id='init', request=dict(subtype='initialize')),
                dict(type='control_request', request_id='usage',
                     request=dict(subtype='get_usage', detached=True, skip_behaviors=True))]
    with tempfile.TemporaryDirectory() as work:
        raw = sp.run(helper['options']()+['--verbose', '--input-format', 'stream-json', '--output-format', 'stream-json'],
                     input=''.join(json.dumps(item)+'\n' for item in controls), env=helper['ENV'], cwd=work,
                     capture_output=True, text=True, timeout=25, check=True).stdout
    for line in raw.splitlines():
        reply = json.loads(line).get('response', {})
        if isinstance(reply, dict) and reply.get('request_id') == 'usage':
            return claude_reading(reply['response']['rate_limits'])
    raise ValueError('No usage reply')


def read_codex():
    calls = [dict(id=1, method='initialize', params=dict(clientInfo=dict(name='sohub-quota', version='1'))),
             dict(method='initialized'), dict(id=2, method='account/rateLimits/read')]
    server = sp.Popen(['codex', 'app-server', '--listen', 'stdio://'], stdin=sp.PIPE, stdout=sp.PIPE,
                      stderr=sp.DEVNULL, text=True)
    try:
        server.stdin.write(''.join(json.dumps(call)+'\n' for call in calls))
        server.stdin.flush()
        deadline = time.monotonic()+20
        while time.monotonic() < deadline and select.select([server.stdout], [], [], deadline-time.monotonic())[0]:
            line = server.stdout.readline()
            if not line:
                break
            reply = json.loads(line)
            if reply.get('id') == 2:
                return codex_reading(reply['result'])
        raise ValueError('No usage reply')
    finally:
        server.terminate()
        server.wait(timeout=8)


def hub(action, data=''):
    # The installation owner recorded for this host. No live Codex session is required.
    settings = ROOT/'local/forge/link.conf'
    if settings.is_symlink() or settings.stat().st_uid != os.getuid() or settings.stat().st_mode & 0o077:
        raise ValueError('Private configuration required')
    actor = str(uuid.UUID(settings.read_text().splitlines()[4]))
    compose, env, _ = runpy.run_path(str(ROOT/'scripts/dev/forge-link.py'))['runtime'](0)
    return sp.run([*compose, 'php', 'scripts/quota.php', action, actor], env=env, input=data, text=True,
                  capture_output=True, timeout=20, check=True).stdout.strip()


def once():
    lines = []
    for name, read in (('claude', read_claude), ('codex', read_codex)):
        try:
            lines.append(json.dumps(read()))
        except (OSError, ValueError, KeyError, TypeError, AttributeError, sp.SubprocessError):
            # The previous value stays and becomes old. Nothing is assumed.
            print(name, 'unavailable', flush=True)
    if lines:
        print(time.strftime('%H:%M:%S'), hub('record', '\n'.join(lines)+'\n'), flush=True)


def running():
    return sp.run([*MUX, 'has-session', '-t', '='+SESSION], stdout=sp.DEVNULL, stderr=sp.DEVNULL).returncode == 0


def capacity(sample, provider, now):
    if sample['provider'] != provider or not 0 <= now - sample['observed'] < 90:
        raise ValueError('Stale reading')
    windows = {w['minutes']:w['used'] for w in sample['windows']}
    if 10080 not in windows or (provider == 'claude' and 300 not in windows):
        raise ValueError('Missing window')
    return max(windows.values())


def current(directory, plan):
    adp = runpy.run_path(str(ROOT/'scripts/dev/adp.py'))
    record = runpy.run_path(str(ROOT/'scripts/dev/authority.py'))['check'](directory,'edit','')
    if record['plan'] != plan or record['holder'] != adp['holder'](directory):
        raise ValueError('Plan changed')
    adp['available'](directory,plan)
    runpy.run_path(str(ROOT/'scripts/dev/evidence.py'))['baseline'](directory,record)
    return record['baseline'], record['holder'], adp['binding'](directory,record['holder'])


def wait_once(directory, provider, plan, read, *, active=current, sleep=time.sleep):
    # No terminal input. The caller stays blocked here and receives one return on renewal.
    identity = active(directory, plan)
    first = read()
    peak = capacity(first,provider,time.time())
    if peak < 99:
        return 'ready'
    periods = {w['minutes'] for w in first['windows']}
    while True:
        sleep(60)
        if active(directory, plan) != identity:
            raise ValueError('Assignment changed')
        try:
            sample = read()
            if periods <= {w['minutes'] for w in sample['windows']} and sample['observed'] > first['observed'] and (
                    capacity(sample,provider,time.time()) < 99):
                break
        except (OSError,ValueError,TypeError,KeyError,sp.SubprocessError):
            continue
    if active(directory, plan) != identity:
        raise ValueError('Plan ended')
    return 'renewed'


def main(args):
    if len(args)==3 and args[0]=='wait' and args[1] in ('codex','claude'):
        directory = ROOT/'local/supervisor'
        print(wait_once(directory,args[1],args[2],read_codex if args[1]=='codex' else read_claude))
    elif args == ['once']:
        once()
    elif args == ['serve']:
        while True:
            try:
                once()
            except (OSError, ValueError, KeyError, sp.SubprocessError) as error:
                print('Hub unavailable', type(error).__name__, flush=True)
            time.sleep(EVERY)
    elif args == ['start']:
        if running():
            sys.exit('Already running.')
        os.umask(0o077)
        sp.run([*MUX, 'new-session', '-d', '-s', SESSION, '-c', str(ROOT), sys.executable, '-IB', str(Path(__file__).resolve()),
                'serve'], check=True)
        print('Reading every', EVERY//60, 'minutes.')
    elif args == ['stop']:
        sp.run([*MUX, 'kill-session', '-t', '='+SESSION], check=True)
        print('Stopped.')
    elif args == ['status']:
        print('Background reader', 'running.' if running() else 'stopped.')
        print(hub('show') or 'No reading yet.')
    else:
        sys.exit(__doc__)


if __name__ == '__main__':
    main(sys.argv[1:])
