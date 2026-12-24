#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Prepare a private Codex link to one explicitly named sibling project on this Forge."""
import json
import os
from pathlib import Path
import runpy
import stat
import subprocess as sp
import sys
import time

DEV = Path(__file__).resolve().parent
links = runpy.run_path(str(DEV/'links.py'))
checks = runpy.run_path(str(DEV/'diagnose.py'))
ROOT = links['ROOT']


def binding(project):
    if not links['NAME'].fullmatch(project) or project == ROOT.name:
        raise ValueError('Expected another project')
    folder = ROOT.parent/project
    path = folder/'local/supervisor/thread'
    if path.resolve() != path or path.stat().st_uid != os.getuid() or not path.is_file():
        raise ValueError('Unverified supervisor binding')
    return folder, links['uuid_of'](path.read_text().strip())


def match(folder, thread, binary, socket, row):
    pane,pid,exe,wd,mode,sync = row.split('|',5)
    if wd != str(folder) or exe != 'codex' or mode != '0' or sync != '0':
        return None
    if not pid.isdigit() or not links['PANE'].fullmatch(pane):
        raise ValueError('Unexpected pane')
    leader = links['proc'](pid)
    bash = leader[1] == '(bash)'
    target = leader[7] if bash else pid
    if not target.isdigit():
        return None
    proc = Path('/proc')/target
    if (proc/'cwd').resolve()!=folder or (proc/'exe').resolve()!=Path(binary):
        return None
    # Match the resumed supervisor and its live transcript. A title never suffices.
    command = (proc/'cmdline').read_bytes().split(b'\0')
    if b'resume' not in command or thread.encode() not in command:
        return None
    logs = checks['rollout_files'](proc/'fd')
    roots = [log for log in logs if log.name.endswith('-'+thread+'.jsonl')]
    if len(roots)!=1 or not checks['belongs_to_root'](roots[0],logs):
        return None
    cfg = dict(client='codex',binary=binary,socket=socket,pane=pane,log=str(roots[0]),bash_child=bash)
    return cfg, links['identity'](cfg)


def resolve(project, label):
    folder, thread = binding(project)
    binary,socket,_,_,actor,org,*_ = checks['binding'](renewal=True)
    links['label_of'](label,64)
    if '/' in label or chr(92) in label:
        raise ValueError('Use a display name')
    rows = checks['output']('tmux','-S',socket,'list-panes','-a','-F',
        '#{pane_id}|#{pane_pid}|#{pane_current_command}|#{pane_current_path}|#{pane_in_mode}|#{synchronize-panes}')
    options = [item for row in rows.splitlines() if (item:=match(folder,thread,binary,socket,row))]
    if len(options)!=1:
        raise ValueError('Expected exactly one matching, resumed foreground supervisor')
    cfg, identity = options[0]
    cfg.update(actor=actor,org=org,label=label+' · ADP',server='FORGE',project=label)
    return cfg, identity


def prepare(name, project, label, apply):
    if not links['NAME'].fullmatch(name) or len(str(links['BASE']/name/'ledger').encode())+42>=108:
        raise ValueError('Invalid or overlong profile name')
    cfg, identity = resolve(project,label)
    if not apply:
        print('One verified foreground supervisor. No profile written.')
        return
    sp.run([sys.executable,'-IB',str(DEV/'authority.py'),'--hook','link'],check=True,cwd=ROOT)
    links['owned'](links['PRIVATE'],stat.S_ISDIR)
    base = links['BASE']
    base.mkdir(mode=0o700,exist_ok=True)
    links['owned'](base,stat.S_ISDIR)
    folder = base/name
    folder.mkdir(mode=0o700,exist_ok=True)
    links['profile_dir'](name)
    if links['active'](name):
        raise ValueError('Profile already active')
    links['exclusive'](name,cfg)
    if (cfg,identity)!=resolve(project,label):
        raise ValueError('Supervisor changed during verification')
    cfg['until']=int(time.time())+86400
    file=folder/'config.json'
    # Existing profiles need explicit review. Never overwrite credentials or renew access here.
    with file.open('x') as out:
        json.dump(cfg,out)
        out.write('\n')
    if links['load'](name)!=cfg:
        raise ValueError('Recheck saved profile')
    print('Private profile verified. Start it separately and approve on the intended device.')


if __name__=='__main__':
    os.umask(0o077)
    if len(sys.argv)!=5 or sys.argv[1] not in ('check','prepare'):
        sys.exit('Usage: profile.py check|prepare NAME PROJECT DISPLAY_NAME')
    try:
        prepare(*sys.argv[2:],sys.argv[1]=='prepare')
    except (OSError,ValueError,sp.SubprocessError) as error:
        sys.exit('Profile unavailable. '+(str(error) if isinstance(error,ValueError) else 'Check host access.'))
