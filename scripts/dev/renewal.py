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


def main():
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
        sp.run(['composer','install','--no-dev','--no-plugins','--no-scripts','--no-interaction',
                '--no-progress','--prefer-dist'], cwd=work, env=env, check=True, timeout=60)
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
