# @author Florent HAZARD <f.hazard@sowapps.com>
"""Prepare the committed tree once per supervised matrix, never share a writable copy."""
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


def materialize(pool, revision, target):
    """Only publish a complete snapshot. A failed preparation stops dependent copies."""
    if (pool.parent != Path('/tmp') or pool.resolve() != pool or not pool.is_dir()
            or not pool.name.startswith('sohub-archive-') or pool.stat().st_uid != os.getuid()
            or pool.stat().st_mode & 0o077 or not re.fullmatch('[a-f0-9]{40}', revision)
            or target.exists() or target.resolve() != target):
        raise ValueError('Invalid private archive destination')
    template = pool/revision
    with os.fdopen(os.open(pool/'build.lock', os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600), 'r+b') as out:
        fcntl.flock(out, fcntl.LOCK_EX)
        if template.exists() and not (pool/'started').is_file():
            raise ValueError('Unowned archive')
        if not template.exists():
            # Exclusive marker makes a failed or interrupted preparation terminal for this run.
            (pool/'started').touch(exist_ok=False)
            with tempfile.TemporaryDirectory(dir=pool) as scratch:
                source = Path(scratch)/'source'
                source.mkdir()
                build(source, revision)
                source.rename(template)
    if not template.is_dir() or template.is_symlink():
        raise ValueError('Invalid archive')
    shutil.copytree(template, target, symlinks=True)


if __name__ == '__main__':
    os.umask(0o077)
    materialize(Path(os.environ.pop('SOHUB_ARCHIVE_POOL')), sys.argv[1], Path(sys.argv[2]))
