#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Explicit local administrator operation. Never invoked by the launcher."""
import argparse
import base64
import fcntl
import hashlib
import json
import os
from pathlib import Path
import runpy
import stat
import subprocess
import sys
import tempfile
import tomllib

policy = runpy.run_path(str(Path(__file__).with_name('mcp-policy.py')))
LIMIT = 1048576


def require(condition):
    if not condition:
        raise ValueError('Unsafe or changed settings')


def profile(client):
    if client == 'codex':
        return Path(os.environ.get('CODEX_HOME',Path.home()/'.codex'))/'config.toml'
    require(client == 'claude')
    return Path(os.environ.get('CLAUDE_CONFIG_DIR',Path.home()/'.claude'))/'settings.json'


def snapshot(path, limit=LIMIT):
    try:
        info = path.lstat()
    except FileNotFoundError:
        return None, 0
    require(stat.S_ISREG(info.st_mode) and info.st_uid==os.getuid() and info.st_nlink==1
            and not info.st_mode & 0o7022 and info.st_size<=limit)
    with open(path,'rb',opener=lambda name,flags: os.open(name,flags|os.O_NOFOLLOW)) as stream:
        require(os.path.samestat(info,os.fstat(stream.fileno())))
        return stream.read(limit+1),stat.S_IMODE(info.st_mode)


def write(path, content, before):
    # Publish a complete private file. Never replace an unexpected profile or recovery file.
    with tempfile.NamedTemporaryFile(dir=path.parent,delete=False) as tmp:
        staged = Path(tmp.name)
        try:
            if content[0] is not None:
                tmp.write(content[0])
                tmp.flush()
                os.fchmod(tmp.fileno(),content[1])
                os.fsync(tmp.fileno())
            require(snapshot(path)==before)
            if content[0] is None:
                path.unlink()
            elif before[0] is None:
                os.link(staged,path)
            else:
                os.replace(staged,path)
        finally:
            staged.unlink(missing_ok=True)


def merge(client, old):
    policy['probe']()
    layers = list(policy['settings'](client))
    require(not policy['restrictions'](client,layers))
    policy['stored'](client,layers)  # Also rejects unexpected Claude server-wide rules.
    fragment = policy['render'](client,True)
    if client=='codex':
        source = (old or b'').decode()
        parsed = tomllib.loads(source)
        servers = parsed.setdefault('mcp_servers',{})
        wanted = tomllib.loads(fragment)['mcp_servers']['sohub_session']
        # Existing TOML blocks can use dotted keys or inline tables. Never rewrite a partial one.
        if 'sohub_session' in servers:
            require(servers['sohub_session']==wanted)
            return old, ''
        require(all('sohub_session' not in layer.get('mcp_servers',{}) for layer in layers))
        servers['sohub_session'] = wanted
        updated = source+'\n'+fragment
        require(tomllib.loads(updated)==parsed)
        return updated.encode(),fragment
    settings = {} if old is None else json.loads(old,object_pairs_hook=policy['distinct'])
    rules = settings.setdefault('permissions',{}).setdefault('allow',[])
    missing = [name for name in policy['CLAUDE'] if name not in rules]
    if not missing:
        return old, ''
    rules.extend(missing)
    updated = (json.dumps(settings,indent=2,ensure_ascii=False,allow_nan=False)+'\n').encode()
    return updated,json.dumps({'permissions':{'allow':missing}},indent=2)


def fingerprint(path, action, before, after):
    digest = hashlib.sha256()
    for part in (os.getuid(),str(path),action,*before,*after):
        digest.update(repr(part).encode()+b'\0')
    return digest.hexdigest()


def apply(client, action, confirm=None):
    require(action in ('install','restore'))
    path = profile(client)
    home = path.parent
    require(home.is_absolute() and home.resolve()==home)
    lock = os.open(home,os.O_DIRECTORY|os.O_NOFOLLOW)
    try:
        info = os.fstat(lock)
        require(info.st_uid==os.getuid() and not info.st_mode & 0o022)
        fcntl.flock(lock,fcntl.LOCK_EX|fcntl.LOCK_NB)
        recovery = home/('.'+path.name+'.sohub-backup')
        before = snapshot(path)
        saved, mode = snapshot(recovery,2*LIMIT)
        if action=='install':
            content, description = merge(client,before[0])
            if not description:
                print('Named settings already present. No change.')
                return
            require(saved is None and len(content)<=LIMIT)
            after = content, before[1] or 0o600
        else:
            require(saved and mode==0o600)
            record = json.loads(saved,object_pairs_hook=policy['distinct'])
            raw = record['original']
            after = (None if raw is None else base64.b64decode(raw,validate=True)),record['mode']
            require(type(after[1]) is int and 0<=after[1]<=0o777 and not after[1]&0o022)
            require(record['original_hash']==fingerprint(path,'original',after,after))
            require(before==after or record['change']==fingerprint(path,'install',after,before))
            description = 'Restore the exact saved profile.' if raw is not None else 'Remove the file created by this installation.'
        token = fingerprint(path,action,before,after)
        print(client,action,path,description,sep='\n')
        if confirm is None:
            print('Preview only. To confirm this exact change use --confirm '+token)
            return
        require(confirm==token)
        if action=='install':
            original = None if before[0] is None else base64.b64encode(before[0]).decode()
            saved = json.dumps(dict(original=original,mode=before[1],change=token,
                                    original_hash=fingerprint(path,'original',before,before))).encode()
            write(recovery,(saved,0o600),(None,0))
            os.fsync(lock)
        if before!=after:
            write(path,after,before)
        os.fsync(lock)
        require(snapshot(path)==after)
        if action=='restore':
            require(snapshot(recovery,2*LIMIT)==(saved,0o600))
            recovery.unlink()
            os.fsync(lock)
        print('Verified on disk. Check the trusted client after restart.')
    finally:
        os.close(lock)


if __name__=='__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action',choices=['install','restore'])
    parser.add_argument('client',choices=['codex','claude'])
    parser.add_argument('--confirm')
    try:
        apply(**vars(parser.parse_args()))
    except (ValueError,OSError,TypeError,AttributeError,KeyError,SyntaxError,RecursionError,subprocess.SubprocessError):
        sys.exit('Could not verify or complete this change. Preserve the profile and any backup. Check restrictions, ownership and concurrent edits.')
