#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Own just the prepared development link. No terminal input or Docker socket in the app."""
import os
from pathlib import Path
import runpy
import signal
import subprocess as sp
import sys
import time

CHECKS = runpy.run_path(str(Path(__file__).with_name('diagnose.py')))
ROOT, PRIVATE, SOCKET = (CHECKS[key] for key in ('ROOT', 'PRIVATE', 'SOCKET'))
MUX = ['tmux', '-S', str(SOCKET), '-f', '/dev/null']
SESSION = 'sohub-link'


def active():
    return sp.run([*MUX, 'has-session', '-t', '=' + SESSION], stderr=sp.DEVNULL).returncode == 0


def monitor(identity, messages):
    for attempt in range(3):
        try:
            if identity != CHECKS['check_target'](allow_paused=True):
                raise ValueError('Target changed')
            return
        except ValueError:
            messages.write(b'Target changed, expired or no longer available.\n')
            raise
        except (OSError, sp.SubprocessError):
            if attempt == 2:
                messages.write(b'Unable to verify target after three checks.\n')
                raise
            time.sleep(.25)


def serve():
    identity = CHECKS['check_target']()
    binary, socket, pane, log, actor, org, label, until = CHECKS['binding']()
    ledger = PRIVATE / 'ledger'
    ledger.mkdir(mode=0o700, exist_ok=True)
    env = dict(PATH='/usr/local/bin:/usr/bin:/bin', HOME=str(Path.home()),
               DOCKER_HOST='unix:///run/user/%s/docker.sock' % os.getuid(), COMPOSE_DISABLE_ENV_FILE='1')
    deadline = time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime(until))
    compose = ['docker', 'compose', '--project-name', 'sohub', '--file', 'docker/compose.forge.yaml',
               '--env-file', 'local/forge/instance.env', 'exec', '-T', '--user', 'www-data', 'sohub',
               'php', 'scripts/offer.php', actor, org, label, deadline]
    host = dict(env, SOHUB_ORIGIN='https://sohub.forge.sowapps.com',
                SOHUB_MCP_ORIGIN='https://sohub-mcp.forge.sowapps.com',
                SOHUB_FORGE_LOOPBACK='1', SOHUB_CODEX_BASH_CHILD='1', SOHUB_SESSION_STEERING='1', SOHUB_SESSION_IMAGES='1',
                 SOHUB_SESSION_SHARING='1', SOHUB_SESSION_OUTBOUND='1')
    link = ['bash', '-ec', 'if [[ -f local/runtime/env.sh ]]; then source local/runtime/env.sh; fi; '
            'exec php scripts/link.php "$@"', 'sohub-link', 'codex', binary, socket, pane, log, str(ledger), label, deadline]

    def stop(*_):
        raise SystemExit(0)

    signal.signal(signal.SIGHUP, stop)
    signal.signal(signal.SIGTERM, stop)
    with (PRIVATE/'link.log').open('wb') as messages:
        offer = sp.Popen(compose, env=env, stdin=sp.PIPE, stdout=sp.PIPE, stderr=messages)
        driver = None
        try:
            driver = sp.Popen(link, env=host, stdin=offer.stdout, stdout=messages, stderr=messages)
            offer.stdout.close()
            while driver.poll() is None:
                if offer.poll() is None:
                    monitor(identity, messages)
                time.sleep(3)
            if driver.returncode:
                messages.write(b'Local driver exited unsuccessfully.\n')
            return driver.returncode
        finally:
            offer.stdin.close()
            for process in [driver, offer]:
                if process and process.poll() is None:
                    process.terminate()
                    try:
                        process.wait(timeout=8)
                    except sp.TimeoutExpired:
                        process.kill()


def main():
    os.chdir(ROOT)
    os.umask(0o077)
    if len(sys.argv) != 2 or sys.argv[1] not in ('start', 'stop', 'status', '_serve'):
        sys.exit('Usage: python3 -IB scripts/dev/forge-link.py start|stop|status')
    if PRIVATE.is_symlink() or PRIVATE.stat().st_uid != os.getuid() or PRIVATE.stat().st_mode & 0o077:
        sys.exit('Expected a private development directory.')
    if sys.argv[1] == '_serve':
        return serve()
    if sys.argv[1] == 'stop':
        if active():
            sp.run([*MUX, 'kill-session', '-t', '=' + SESSION], check=True)
        return 0
    if sys.argv[1] == 'start' and not active():
        CHECKS['check_target']()
        (PRIVATE/'link.log').write_bytes(b'')
        sp.run([*MUX, 'new-session', '-d', '-s', SESSION, '-c', str(ROOT),
                sys.executable, '-IB', str(Path(__file__).resolve()), '_serve'], check=True)
        for _ in range(24):
            time.sleep(.5)
            log = PRIVATE/'link.log'
            if not active() or (log.is_file() and b'Waiting for device approval.' in log.read_bytes()[-4096:]):
                break
    if not active():
        sys.exit('Link inactive.')
    log = (PRIVATE/'link.log').read_bytes()[-4096:]
    if b'Session registered.' in log or b'Reply confirmed.' in log:
        print('Session registered.')
    elif b'Waiting for the original pane to resume.' in log:
        print('Waiting for the original pane to resume.')
    elif b'Waiting for device approval.' in log:
        print('Waiting for device approval.')
    else:
        sys.exit('Link state unavailable.')


if __name__ == '__main__':
    try:
        sys.exit(main())
    except (ValueError, OSError, sp.SubprocessError):
        sys.exit('Check the local configuration, process and private log.')
