#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Read-only, bounded checks. No shell evaluation, retries, permission requests or policy changes."""
import json
import os
from pathlib import Path
import runpy
import shutil
import subprocess as sp
import sys
import time

ROOT = Path(__file__).resolve().parents[2]
HOST_SCRIPT = 'scripts/dev/forge.sh'
OBSERVATIONS = {'session status':'sessions', 'delivery queue':'queue', 'running revision':'revision'}
# Policy input is never used as executable input.
CALLS = {
    **{name:('bash',HOST_SCRIPT,action) for name,action in OBSERVATIONS.items()},
    'client status': ('python3','-IB','scripts/dev/agent.py','--mcp','status'),
    'release tests': ('python3','-IB','scripts/dev/work.py','release'),
    'live diagnostics': ('python3','-IB','scripts/dev/preflight.py','--live'),
}


def policy(command, rules, run=sp.run, timeout=3):
    if not rules:
        return 'unknown'
    args = ['codex','execpolicy','check']
    for path in rules:
        args.extend(('--rules', str(path)))
    try:
        job = run([*args,'--',*command], cwd=ROOT, stdin=sp.DEVNULL,
                  capture_output=True, timeout=timeout, check=True)
        result = json.loads(job.stdout)
        value = result.get('decision') if isinstance(result,dict) else None
        return value if value in ('allow','prompt','forbidden') else 'unknown'
    except (ValueError, OSError, sp.SubprocessError):
        return 'unknown'


def parent_client():
    """Inspect only the nearest installed native client's arguments. Never print them."""
    clients = {Path(path).resolve():name for name in ('codex','claude') if (path:=shutil.which(name))}
    pid = os.getppid()
    for _ in range(64):
        if pid <= 1:
            break
        process = Path('/proc',str(pid))
        client = clients.get((process/'exe').resolve(strict=True))
        if client:
            argv = (process/'cmdline').read_bytes().rstrip(b'\0').split(b'\0')
            return client, [os.fsdecode(arg) for arg in argv]
        pid = int((process/'stat').read_text().rpartition(')')[2].split()[1])
    return None, []


def session_tools():
    try:
        client, argv = parent_client()
        if client:
            runpy.run_path(str(ROOT/'scripts/dev/adp.py'))['mcp_permissions'](client, argv)
            return
    except (ValueError, OSError, IndexError):
        pass
    print('SoHub MCP · running client unavailable. Check access from inside the supervisor session.')


def inspect():
    session_tools()
    home = Path(os.environ.get('CODEX_HOME',Path.home()/'.codex'))
    try:
        rules = sorted((home/'rules').glob('*.rules')) if shutil.which('codex') else []
    except OSError:
        rules = []
    end = time.monotonic()+5
    decisions = {}
    for name, command in CALLS.items():
        remaining = end-time.monotonic()
        decisions[name] = policy(command, rules, timeout=min(remaining,3)) if remaining>0 else 'unknown'
    print('Local Codex rules only. No listed command executed or permission granted.')
    for decision in ('allow','prompt','forbidden','unknown'):
        names = [name for name, result in decisions.items() if result==decision]
        if names:
            print(decision, '·', ', '.join(names))
    print('Skip optional escalations. Continue independent checks. Verify any required host access before leaving.')


def observe(action):
    script = ROOT/HOST_SCRIPT
    if action not in OBSERVATIONS.values() or not script.is_file() or script.resolve()!=script:
        raise ValueError('Expected a fixed Forge observation')
    isolated = runpy.run_path(str(ROOT/'scripts/dev/check_time.py'))['isolated_process']
    with isolated(['bash',HOST_SCRIPT,action], cwd=ROOT, stdout=sp.PIPE, stderr=sp.DEVNULL, text=True) as job:
        output,_ = job.communicate(timeout=6)
        if job.returncode:
            raise ValueError('Observation failed')
        return output


def live(probe=observe):
    # A single optional observation must not hold up the others.
    failed = False
    for name,action in OBSERVATIONS.items():
        try:
            print(name, probe(action)[:4096].strip(), sep='\n')
        except (OSError,sp.SubprocessError,ValueError):
            failed = True
            print(name, 'unavailable')
    return int(failed)


if __name__ == '__main__':
    if len(sys.argv)==1:
        inspect()
    elif sys.argv[1:]==['--live']:
        sys.exit(live())
    else:
        sys.exit('Usage: preflight.py [--live]')
