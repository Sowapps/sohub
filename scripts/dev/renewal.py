#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Run one mobile renewal exercise against a disposable copy of the committed tree."""
from pathlib import Path
import os
import shutil
import runpy
import subprocess as sp
import sys
import tempfile


def cache_files(root, env):
    value = sp.check_output(['composer','--no-plugins','--no-scripts','config','cache-files-dir','--absolute'],
                            cwd=root, env=dict(env, COMPOSER_DISABLE_NETWORK='1'), timeout=20, text=True, stderr=sp.PIPE)
    return Path(value.strip())


def install_packages(work, env, *, timeout=None):
    """Composer refreshes cache access times even offline, changing the source inode's ctime."""
    source = cache_files(work, env)
    if not source.is_absolute() or source.resolve() in (Path('/'), Path.home()):
        raise ValueError('Unsafe Composer cache')
    with tempfile.TemporaryDirectory(prefix='sohub-packages-') as scratch:
        files = Path(scratch)/'files'
        # A link in the copy could still touch the original archive. Do not follow it.
        shutil.copytree(source, files, symlinks=True)
        if any(path.is_symlink() for path in files.rglob('*')):
            raise ValueError('Unexpected Composer cache link')
        private = dict(env, COMPOSER_DISABLE_NETWORK='1', COMPOSER_CACHE_DIR=scratch)
        if cache_files(work, private) != files:
            raise ValueError('Composer did not select the private cache')
        sp.run(['composer','install','--no-dev','--no-plugins','--no-scripts','--no-interaction',
                '--no-progress','--prefer-dist'], cwd=work, env=private, check=True, timeout=timeout)


def main():
    if sys.argv[1:] == ['--archive']:
        directory = Path.cwd()
        if directory.name != 'source' or not directory.parent.name.startswith('sohub-check-'):
            sys.exit('Expected the disposable checks archive.')
        install_packages(directory,os.environ)
        return
    if len(sys.argv) != 2 or sys.argv[1] not in ('codex', 'claude'):
        sys.exit('Usage: python3 -IB scripts/dev/renewal.py codex|claude')
    root = Path(__file__).resolve().parents[2]
    # Propagate supervisor stops through the same cleanup path as a timeout.
    runpy.run_path(str(root/'tests/terminal.py'))['interruptible']()
    runtime = root/'local/runtime'
    env = {key: os.environ[key] for key in ('HOME','PATH','PLAYWRIGHT_BROWSERS_PATH') if key in os.environ}
    if (runtime/'env.sh').is_file():
        lines = sp.check_output(['bash','-ec','source local/runtime/env.sh; env -0'], cwd=root, env=env)
        for line in lines.decode().split('\0'):
            name, _, value = line.partition('=')
            if name in ('PATH','LD_LIBRARY_PATH','PHPRC','PHP_INI_SCAN_DIR','COMPOSER_HOME'):
                env[name] = value
        env['SOHUB_TEST_PREFIX'] = str(runtime/'root')
    gateway = shutil.which('nginx', path=env['PATH'])
    if not gateway:
        sys.exit('A local nginx test binary is required.')
    env.update(COMPOSER_DISABLE_NETWORK='1', SOHUB_TEST_SHARING='1', SOHUB_TEST_RENEWAL='1',
               SOHUB_TEST_NGINX=gateway)
    with tempfile.TemporaryDirectory(prefix='sohub-renew-') as work:
        with sp.Popen(['git','archive','HEAD'], cwd=root, stdout=sp.PIPE, env=env) as archive:
            sp.run(['tar','-x'], stdin=archive.stdout, cwd=work, env=env, check=True)
            if archive.wait():
                sys.exit('Archive failed.')
        install_packages(work,env,timeout=60)
        with sp.Popen([sys.executable, '-IBu', 'tests/bridge.py', sys.argv[1]], cwd=work, env=env,
                      start_new_session=True) as test:
            try:
                return test.wait(timeout=240)
            finally:
                # A hard timeout bypasses the cleanup of the private terminal and database.
                if test.poll() is None:
                    test.terminate()
                    try:
                        test.wait(timeout=30)
                    except sp.TimeoutExpired:
                        test.kill()


if __name__ == '__main__':
    os.umask(0o077)
    sys.exit(main())
