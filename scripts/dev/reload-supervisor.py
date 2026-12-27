#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Replace one outdated Forge observer supervisor through its normal recovery guard."""
import os
from pathlib import Path
import runpy
import signal
import stat
import subprocess as sp
import sys
import time

CHECK = runpy.run_path(str(Path(__file__).with_name('relay-check.py')))
LINK = CHECK['links']


def eligible(report):
    return (report['ready_for_reload'] and report['health']=='healthy'
            and report['supervisor']['inherited'] and report['supervisor']['outdated']
            and report['pairing']['recovery_frame'] and report['submissions']=='idle')


def snapshot(name):
    if not LINK['guarding']() or not eligible(CHECK['inspect'](name)):
        raise ValueError('Check the recovery guard and supervisor before an update.')
    cfg = LINK['load'](name)
    pin = LINK['identity'](cfg)
    pid = LINK['relay'](name)
    owner = CHECK['supervisor'](name,pid)
    folder = CHECK['RUNTIME']/str(os.getuid())/'sohub-links'/name
    LINK['owned'](folder,stat.S_ISDIR)
    LINK['remember'](folder,cfg,pin,True)
    # A supervisor with an anonymous turn buffer cannot be restarted this way.
    for entry in ('frame','turns'):
        LINK['owned'](folder/entry,stat.S_ISREG,0o600)
    if not any(item.exists() and item.samefile(folder/'turns') for item in (CHECK['PROC']/str(owner)/'fd').iterdir()):
        raise ValueError('No persistent reply buffer.')
    ledger = LINK['profile_dir'](name)/'ledger'
    endpoint, = ledger.glob('*.sock')
    if LINK['resume'](name,pin,check_only=True) or CHECK['submissions'](ledger)!='idle':
        raise ValueError('Registration changed.')
    return owner,pid,pin,cfg,endpoint,endpoint.stat().st_ctime_ns


def replace(name):
    before = snapshot(name)
    owner,pid,pin,cfg,endpoint,stamp = before
    handle = os.pidfd_open(owner)
    try:
        if snapshot(name)!=before:
            raise ValueError('Supervisor changed during verification.')
        # TERM on the managed supervisor preserves the frame and buffer.
        # Never signal the agent, its terminal or the independently owned guard.
        signal.pidfd_send_signal(handle,signal.SIGTERM)
    finally:
        os.close(handle)
    for _ in range(120):
        time.sleep(.5)
        try:
            if LINK['state'](name)!='registered' or LINK['relay'](name)==pid:
                continue
            current = CHECK['inspect'](name)
            if (current['health']=='healthy' and current['supervisor']['outdated'] is False
                    and current['relay']['outdated'] is False and LINK['load'](name)==cfg
                    and endpoint.is_socket() and endpoint.stat().st_ctime_ns!=stamp
                    and LINK['resume'](name,pin,check_only=True)==0):
                return
        except (OSError,ValueError,sp.SubprocessError):
            continue
    raise ValueError('Recovery unconfirmed. Inspect the relay before further action.')


if __name__=='__main__':
    args = sys.argv[1:]
    if len(args)!=2 or args[0] not in ('check','apply') or not LINK['NAME'].fullmatch(args[1]):
        sys.exit('Usage: reload-supervisor.py check|apply NAME')
    try:
        sp.run([sys.executable,'-IB','scripts/dev/authority.py','continuity'],cwd=LINK['ROOT'],check=True)
        if args[0]=='apply':
            replace(args[1])
            print('Supervisor replaced. Same contact and client verified.')
        else:
            snapshot(args[1])
            print('Outdated supervisor eligible for guarded recovery.')
    except (OSError,ValueError,sp.SubprocessError):
        sys.exit('Supervisor update unconfirmed. Run relay-check.py before any further action.')
