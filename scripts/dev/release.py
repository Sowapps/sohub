#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Stage a small, immutable Forge release. Only the application directories cross the bind mounts."""
import hashlib
import io
import os
from pathlib import Path
import re
import shutil
import subprocess as sp
import tarfile
import tempfile

ROOT = Path(__file__).resolve().parents[2]
PRIVATE = ROOT/'local/forge'
PARTS = ('public','src','web','scripts','database')
SCRIPTS = tuple('scripts/'+name+'.php' for name in
                ('agents','delivery-wake','health','history','install','lease','migrate','offer','quota','realtime','refresh','reopen','resume','worker','workstation'))
FILES = ('public','src','web','database',*SCRIPTS)
ENVIRONMENT = ('composer.json','composer.lock','docker/forge.conf','docker/forge-keys.sh')
BUILD = (*ENVIRONMENT,'docker/Dockerfile')
STACK = ('docker/compose.forge.yaml','docker/nginx.conf','docker/forge-database.sh',
         'docker/maintenance.html','scripts/dev/android-check.py')


def git(*args):
    return sp.check_output(['git',*args],cwd=ROOT)


def sha(value):
    if not isinstance(value,str) or not re.fullmatch('[a-f0-9]{40}', value):
        raise ValueError('Invalid revision.')
    return value


def head():
    return sha(git('rev-parse','HEAD').decode().strip())


def recipe(data):
    # The former all-in-one image copied application files between these
    # stages. Its runtime is reusable only with identical inputs and mounts
    # masking all of those application directories.
    if b'FROM application AS forge\n' in data:
        prefix, rest = data.split(b'FROM platform AS application\n',1)
        return prefix+b'FROM dependencies AS forge\nCOPY docker/forge.conf'+rest.split(
            b'COPY docker/forge.conf',1)[1].split(b'FROM application AS test\n')[0]
    return data.split(b'FROM platform AS application\n')[0]


def runtime(revision, base):
    digest=hashlib.sha256(base.encode())
    for name in BUILD:
        data=git('show',sha(revision)+':'+name)
        digest.update(hashlib.sha256(recipe(data) if name=='docker/Dockerfile' else data).digest())
    return digest.hexdigest()


def compatible(first,second,paths):
    return not git('diff','--name-only',sha(first),sha(second),'--',*paths)


def tracked():
    if git('diff','--name-only','HEAD','--',*STACK,*BUILD,'scripts/dev/forge.sh',
           'scripts/dev/release.py','scripts/dev/deploy.py','scripts/dev/authority.py','scripts/dev/live-check.php'):
        raise ValueError('Deployment inputs have uncommitted changes.')


def contents(revision):
    # A rollback can target a release from before live continuation existed.
    # Check that revision's tree, never the developer's working files.
    present = set(git('ls-tree','--name-only',sha(revision),'--',*SCRIPTS).decode().split())
    files = tuple(path for path in FILES if path not in SCRIPTS or path in present)
    raw=git('archive','--format=tar',sha(revision),'--',*files)
    with tarfile.open(fileobj=io.BytesIO(raw),mode='r:') as archive:
        for member in archive:
            path=Path(member.name)
            if path.is_absolute() or '..' in path.parts or path.parts[0] not in PARTS:
                raise ValueError('Unexpected archive entry.')
            if member.isdir():
                continue
            if not member.isfile() or (path.parts[0]=='scripts' and str(path) not in SCRIPTS):
                raise ValueError('Only regular application files may be mounted.')
            yield path, archive.extractfile(member).read()


def stage(revision):
    parent=PRIVATE/'releases'
    parent.mkdir(exist_ok=True,mode=0o700)
    if parent.is_symlink() or parent.stat().st_mode & 0o077:
        raise ValueError('Expected a private release store.')
    target=parent/sha(revision)
    if target.is_symlink():
        raise ValueError('Unexpected release link.')
    files=dict(contents(revision))
    if {p.parts[0] for p in files}!=set(PARTS):
        raise ValueError('Incomplete release.')
    if target.exists():
        verify(target,files)
        return target
    temporary=Path(tempfile.mkdtemp(dir=parent))
    try:
        for name,data in files.items():
            dest=temporary/name
            dest.parent.mkdir(parents=True,exist_ok=True)
            dest.write_bytes(data)
            dest.chmod(0o444)
        for directory in temporary.rglob('*'):
            if directory.is_dir():
                directory.chmod(0o755)
        verify(temporary,files)
        temporary.rename(target)
    finally:
        if temporary.exists():
            shutil.rmtree(temporary)
    return target


def verify(folder,files):
    actual=set()
    for path in folder.rglob('*'):
        if path.is_symlink():
            raise ValueError('Unexpected link in release.')
        if path.is_dir():
            continue
        name=path.relative_to(folder)
        if not path.is_file() or path.stat().st_nlink!=1 or files.get(name)!=path.read_bytes():
            raise ValueError('Staged content differs from the commit.')
        actual.add(name)
    if actual!=files.keys():
        raise ValueError('Incomplete staged content.')
