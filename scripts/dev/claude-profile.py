#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Prepare only the explicitly bound, interactive project lead's new profile."""
import json
import os
from pathlib import Path
import runpy
import shutil
import subprocess as sp
import sys
import time

DEV = Path(__file__).resolve().parent
ROOT = DEV.parents[1]
ADP = runpy.run_path(str(DEV/'adp.py'))
LINK = runpy.run_path(str(DEV/'links.py'))
NAME = 'claude-lead'


def resolve():
    directory = ADP['home']()
    if directory != ROOT/'local/supervisor':
        raise ValueError('Primary checkout required')
    thread = ADP['binding'](directory,'claude')
    socket = ADP['claude_socket'](directory)
    binary = Path(shutil.which('claude')).resolve()
    pane, pid = sp.check_output(['tmux','-S',socket,'display-message','-p',
        '-t','=adp-sohub-claude:','#{pane_id} #{pane_pid}'], text=True, timeout=5).split()
    proc = Path('/proc',pid)
    if (proc/'cwd').resolve()!=ROOT or not ADP['running_claude'](proc,thread,ROOT,binary):
        raise ValueError('Different process')
    binary = (proc/'exe').resolve()
    args = (proc/'cmdline').read_bytes().split(b'\0')
    if not any(k in (b'--session-id', b'--resume') and v==thread.encode()
               for k,v in zip(args,args[1:])):
        raise ValueError('Different session')
    options = ADP['claude_options'](directory,thread)
    for key,value in zip(options[::2],options[1::2]):
        if [v for k,v in zip(args,args[1:]) if k == key.encode()] != [value.encode()]:
            raise ValueError('Wrong lead configuration')
    log, = (Path.home()/'.claude/projects').glob('*/'+thread+'.jsonl')
    if log.resolve()!=log or not log.is_file() or log.stat().st_uid!=os.getuid():
        raise ValueError('Unverified transcript')
    with log.open() as stream:
        models = [r['message'].get('model','') for r in map(json.loads,stream)
                   if r.get('sessionId')==thread and r.get('cwd')==str(ROOT)
                   and r.get('type')=='assistant' and not r.get('isApiErrorMessage')
                   and r.get('message',{}).get('stop_reason')=='end_turn'
                   ]
        model = options[1]
        if not models or not (models[-1]==model or models[-1].startswith('claude-'+model+'-')):
            raise ValueError('First turn unfinished or model differs')
    _,_,_,_,actor,org,*_ = runpy.run_path(str(DEV/'diagnose.py'))['binding']()
    cfg = dict(client='claude',socket=socket,pane=pane,binary=str(binary),log=str(log),
               bash_child=False,actor=actor,org=org,label='ADP SoHub Claude',
               project='SoHub',server='FORGE')
    return cfg, LINK['identity'](cfg)


def prepare():
    sp.run([sys.executable,'-IB',DEV/'authority.py','mobile'],cwd=ROOT,check=True)
    config, identity = resolve()
    base = LINK['BASE']
    base.mkdir(mode=0o700,exist_ok=True)
    if base.resolve()!=base or base.stat().st_uid!=os.getuid() or base.stat().st_mode & 0o077:
        raise ValueError('Private directory required')
    directory = base/NAME
    if os.path.lexists(directory):
        raise ValueError('Reconcile existing profile')
    LINK['exclusive'](NAME,config)
    if resolve() != (config,identity):
        raise ValueError('Changed target')
    directory.mkdir(mode=0o700)
    config['until']=int(time.time())+86390
    with (directory/'config.json').open('x') as out:
        json.dump(config,out)
    if LINK['load'](NAME)!=config:
        raise ValueError('Invalid profile')
    print('New profile prepared. Start separately and approve on the intended device.')


if __name__=='__main__':
    os.umask(0o077)
    try:
        if sys.argv[1:]==['check']:
            resolve()
            print('Bound Claude process and first completed turn verified.')
        elif sys.argv[1:]==['prepare']:
            prepare()
        else:
            sys.exit('Usage: claude-profile.py check|prepare')
    except (OSError,ValueError,TypeError,KeyError,sp.SubprocessError):
        sys.exit('Check the active scope, profile, native client, first completed turn and controller.')
