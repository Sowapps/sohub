#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Encrypted, verified copy of the Forge database. Run through scripts/dev/forge.sh backup.

Uses scripts/backup.php with the database container's own pg_dump. Restoring stays a separate,
approved operation in an isolated database. Images and keys live in other volumes.
"""
import os
from pathlib import Path
import secrets
import stat
import subprocess as sp
import sys
import tempfile
import time

ROOT = Path(__file__).resolve().parents[2]
PRIVATE = ROOT/'local/forge'
CONTAINER = 'sohub-database-1'
RUNTIME = 'if [[ -f local/runtime/env.sh ]]; then source local/runtime/env.sh; fi; export PATH="$SHIM:$PATH" PGDATABASE="$DATABASE"; exec "$@"'
READ = ('require "vendor/autoload.php"; Sowapps\\SoHub\\Infrastructure\\Backup::open(fopen($argv[1],"rb"),'
        'file_get_contents(getenv("SOHUB_BACKUP_KEY_FILE")),fopen("php://stdout","wb"));')


def private_key(path):
    try:
        with open(os.open(path, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600), 'wb') as out:
            out.write(secrets.token_bytes(32))
    except FileExistsError:
        pass
    info = path.lstat()
    if not stat.S_ISREG(info.st_mode) or info.st_mode & 0o077 or info.st_uid != os.getuid() or info.st_size != 32:
        raise ValueError('Unsafe backup key')


def tables(listing):
    """A readable archive names the core tables. An empty or foreign one does not."""
    found = {line.split()[-2] for line in listing.splitlines() if ' TABLE DATA ' in line}
    if not {'message', 'delivery', 'contact_point', 'access_context'} <= found:
        raise ValueError('Incomplete archive')
    return len(found)


def main():
    os.umask(0o077)
    folder = PRIVATE/'backups'
    folder.mkdir(mode=0o700, exist_ok=True)
    if folder.resolve() != folder or folder.stat().st_mode & 0o077:
        raise ValueError('Unsafe backup folder')
    key = PRIVATE/'backup.key'
    private_key(key)
    target = folder/time.strftime('sohub-%Y%m%d-%H%M%S.db.enc')
    with tempfile.TemporaryDirectory() as shim:
        dump = Path(shim)/'pg_dump'
        dump.write_text(f'#!/bin/sh\nexec docker exec -i {CONTAINER} pg_dump --username=sohub "$@"\n')
        dump.chmod(0o700)
        # The private runtime sets its own PGDATABASE. The name is applied after loading it.
        env = dict(os.environ, SHIM=shim, DATABASE='sohub', SOHUB_BACKUP_KEY_FILE=str(key))

        def php(*args, **options):
            return sp.run(['bash', '-ec', RUNTIME, 'backup', 'php', *args], cwd=ROOT, env=env, timeout=120, check=True, **options)
        php('scripts/backup.php', 'create', str(target), stdout=sp.DEVNULL)
        php('scripts/backup.php', 'verify', str(target), stdout=sp.DEVNULL)
        clear = php('-r', READ, '--', str(target), stdout=sp.PIPE).stdout
    listing = sp.run(['docker', 'exec', '-i', CONTAINER, 'pg_restore', '--list'], input=clear,
                     stdout=sp.PIPE, timeout=60, check=True).stdout.decode()
    try:
        count = tables(listing)
    except ValueError:
        # Created a moment ago by this command, and proven unusable.
        target.unlink()
        raise
    print(f'Verified backup {target.relative_to(ROOT)}, {target.stat().st_size//1024} KiB, {count} tables.')


if __name__ == '__main__':
    try:
        main()
    except (OSError, ValueError, IndexError, sp.SubprocessError) as error:
        sys.exit(f'No verified backup ({type(error).__name__}).')
