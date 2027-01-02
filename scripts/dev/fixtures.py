# @author Florent HAZARD <f.hazard@sowapps.com>
"""Prepare immutable inputs once per supervised matrix. Only copies are used by tests."""
import fcntl
import os
from pathlib import Path
import re
import runpy
import shutil
import subprocess as sp
import sys
import tempfile


def build(path, revision):
    with sp.Popen(['git', 'archive', revision], stdout=sp.PIPE) as archive:
        sp.run(['tar', '-xf', '-', '-C', path], check=True, stdin=archive.stdout)
        if archive.wait():
            raise ValueError('Archive failed')
    packages = runpy.run_path(str(Path(__file__).with_name('renewal.py')))
    packages['install_packages'](path, os.environ)


def init_database(path):
    """Only for local disposable clusters. The template is never started."""
    sp.run(['initdb', '--no-sync', '-D', path, '--auth-local=trust', '--auth-host=reject',
            '--locale=C.UTF-8'], check=True, stdout=sp.DEVNULL)


def materialize(pool, revision, target, *, database=False):
    """Only publish a complete snapshot. A failed preparation stops dependent copies."""
    if (pool.parent != Path('/tmp') or pool.resolve() != pool or not pool.is_dir()
            or not pool.name.startswith('sohub-archive-') or pool.stat().st_uid != os.getuid()
            or pool.stat().st_mode & 0o077 or not re.fullmatch('[a-f0-9]{40}', revision)
            or target.exists() or target.resolve() != target):
        raise ValueError('Invalid private archive destination')
    prefix = 'database-' if database else ''
    template = pool/(prefix+revision)
    started = pool/(prefix+'started')
    with os.fdopen(os.open(pool/'build.lock', os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600), 'r+b') as out:
        fcntl.flock(out, fcntl.LOCK_EX)
        if database and not (pool/revision).is_dir():
            raise ValueError('Database preparation requires the matching source')
        if template.exists() and not started.is_file():
            raise ValueError('Unowned archive')
        if not template.exists():
            # Exclusive marker makes a failed or interrupted preparation terminal for this run.
            started.touch(exist_ok=False)
            with tempfile.TemporaryDirectory(dir=pool) as scratch:
                source = Path(scratch)/'source'
                source.mkdir()
                if database:
                    init_database(source)
                else:
                    build(source, revision)
                source.rename(template)
    if not template.is_dir() or template.is_symlink():
        raise ValueError('Invalid archive')
    if database and (not (template/'PG_VERSION').is_file() or (template/'postmaster.pid').exists()):
        raise ValueError('Expected an unused database template')
    shutil.copytree(template, target, symlinks=True)


if __name__ == '__main__':
    os.umask(0o077)
    if len(sys.argv) == 3 and sys.argv[1] == '--database':
        destination = Path(sys.argv[2])
        if destination.exists() or destination.resolve() != destination:
            raise SystemExit('Expected a new local cluster')
        init_database(destination)
        sys.exit(0)
    pool = Path(os.environ.pop('SOHUB_ARCHIVE_POOL'))
    if len(sys.argv) not in (3, 4):
        raise SystemExit('Expected revision, source and optionally an empty database destination')
    materialize(pool, sys.argv[1], Path(sys.argv[2]))
    if len(sys.argv) == 4:
        materialize(pool, sys.argv[1], Path(sys.argv[3]), database=True)
