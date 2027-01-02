#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Project a private, read-only status onto the authenticated FORGE workshop."""
import json
import os
from pathlib import Path
import runpy
import subprocess as sp
import sys
import tempfile
import time

ROOT = Path(__file__).resolve().parents[2]
SERVICE = runpy.run_path(str(Path(__file__).with_name('assistant_service.py')))
SHARE = ROOT / 'share'


def step(service, account, observed):
    """No client prompts without a current service and an unambiguous grant."""
    if service['state'] != 'ready':
        return {'stale':'unknown', 'authorization':'budget', 'credential':'key', 'provider':'provider',
                'workspace':'provider', 'workspace-missing':'provider'}.get(service['reason'], 'offline')
    if not account.get('registered') or account.get('older_omitted') or not account.get('grants'):
        return 'setup'
    grants = [g for g in account['grants'] if g['connection'] != 'withdrawn']
    if not grants:
        return 'consent'
    if len(grants) != 1:
        return 'setup'
    grant, = grants
    state = grant['connection']
    if state == 'awaiting consent':
        return 'consent'
    if state == 'awaiting exchange':
        return 'blocked' if observed.get('authorization_code',{}).get('status',0) >= 400 else 'pending'
    if state not in ('awaiting MCP authentication', 'MCP authenticated'):
        return 'setup'
    listing = observed.get('tools/list', {})
    if any(observed.get(stage, {}).get('at',0) > listing.get('at',0)
           for stage in ('authorization_code','refresh_token')):
        listing = {}
    for stage in ('authorization_code', 'refresh_token', 'tools/list', 'tools/call', 'tool-post'):
        event = observed.get(stage)
        if event and event['at'] >= listing.get('at',0) and (event['status'] >= 400 or 'error' in event):
            return 'blocked'
    if state == 'awaiting MCP authentication' or not listing:
        return 'tools'
    if listing.get('tools') == 0:
        return 'empty'
    # Events are outside the tools catalogue. Never infer a peer right from a wake.
    expected = {'not selected':'personal', 'granted':'with_peers'}.get(grant.get('peer'))
    if not expected or listing.get('status') != 200:
        return 'blocked'
    if listing.get('stable') is not True and listing.get(expected) is not True:
        return 'blocked'
    wake = grant.get('wake')
    if wake in ('expired','no personal subscription','attempts stopped'):
        return 'renew'
    if wake not in ('not selected','subscribed','callback accepted','attempt pending'):
        return 'blocked'
    return {'no incoming message':'exchange','waiting for receipt':'sent',
            'receipt recorded':'receipt','reply recorded':'reply'}.get(grant.get('latest'),'blocked')


def inspect(client):
    command = ['docker','compose','--project-name','sohub','--file','docker/compose.forge.yaml',
               '--env-file','local/forge/instance.env','exec','-T','--user','www-data','sohub',
               'php','scripts/install.php','--assistant-status',client]
    env = dict(PATH='/usr/bin:/bin:/usr/local/bin', HOME=str(Path.home()),
               DOCKER_HOST=f'unix:///run/user/{os.getuid()}/docker.sock', COMPOSE_DISABLE_ENV_FILE='1')
    return json.loads(sp.check_output(command, cwd=ROOT, timeout=8, env=env, stderr=sp.DEVNULL))


def current():
    service = SERVICE['status']()
    if service['state'] != 'ready':
        return step(service, {}, {})
    try:
        grant = SERVICE['authorization']()
        account = inspect(grant.client_id)
        observations = SERVICE['read'](SERVICE['RUNTIME'] / 'observations.json')
        if SERVICE['status']()['state'] != 'ready' or SERVICE['authorization']() != grant:
            return 'unknown'
        return step(service, account, observations)
    except Exception:
        return 'unknown'  # Never copy a provider error or a diagnostic payload.


def publish(name, content):
    if SHARE.is_symlink() or not SHARE.is_dir():
        raise ValueError('Missing authenticated workshop')
    with tempfile.NamedTemporaryFile(dir=SHARE, mode='w', delete_on_close=False) as out:
        out.write(content)
        out.flush()
        os.fchmod(out.fileno(), 0o644)
        os.replace(out.name, SHARE / name)


def main(args):
    if args == ['install']:
        template = (ROOT / 'docs/design/assistant-link.html').read_text()
        if template.count('data-view="demo"') != 1:
            raise ValueError('Unrecognized template')
        publish('foxie-connexion.html',template.replace('data-view="demo"','data-view="live"'))
    elif args not in (['refresh'], ['watch']):
        sys.exit('Expected install, refresh or watch')
    while True:
        publish('foxie-state.json',json.dumps(dict(stage=current(), at=int(time.time()))))
        if args != ['watch']:
            return
        time.sleep(30)


if __name__ == '__main__':
    main(sys.argv[1:])
