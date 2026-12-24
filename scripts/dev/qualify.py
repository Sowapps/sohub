#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Check a fresh runtime separately from the active release and its private volumes."""
from pathlib import Path
import os
import runpy
import subprocess as sp
import sys
import uuid

deploy=runpy.run_path(str(Path(__file__).with_name('deploy.py')))
release=deploy['release']
root=release['ROOT']
check_keys="""
set -euo pipefail
for file in /var/lib/sohub/{issuer.pem,audit.key,push.pem}; do
    test -s "$file" && test ! -L "$file" || exit 1
    test "$(stat -c '%u:%a' "$file")" = "$(id -u):600"
done
test "$(stat -c '%u:%a' /var/lib/sohub)" = "$(id -u):700"
echo "Private key ownership and permissions passed."
"""


def fresh():
    rev=release['head']()
    release['tracked']()
    base=deploy['image_id'](deploy['BASE'])
    if not base:
        sys.exit('Prepare the project base first.')
    label='sowapps/forge-sohub:check-'+uuid.uuid4().hex
    archive=release['git']('archive',rev,'--',*release['BUILD'])
    args=['docker','run','--rm','--pull','never','--network','none','--read-only','--init',
          '--pids-limit','128','--cpus','1','--memory','512m','--user','www-data',
          '--security-opt','no-new-privileges','--entrypoint','bash']
    try:
        sp.run(['docker','build','-f','docker/Dockerfile','--target','forge','--build-arg',
                'PHP_IMAGE='+deploy['BASE'],'--tag',label,'-'],input=archive,check=True,timeout=600)
        if deploy['image_id'](deploy['BASE'])!=base:
            sys.exit('PHP base changed during qualification.')
        # No installation secrets, credentials or runtime tag are mounted.
        sp.run([*args,'--tmpfs','/var/lib/sohub:uid=33,gid=33,mode=0700,size=1m',label,'-ec',"""
set -euo pipefail
test -f vendor/autoload.php
test ! -e src && test ! -e public && test ! -e web || exit 1
if command -v node || command -v npm; then exit 1; fi
php -r 'exit(PHP_MAJOR_VERSION===8 && PHP_MINOR_VERSION===5 && extension_loaded("pdo_pgsql") ? 0 : 1);'
bash forge-keys.sh
identity=$(stat -c '%i %y' /var/lib/sohub/{issuer.pem,audit.key,push.pem})
bash forge-keys.sh
test "$identity" = "$(stat -c '%i %y' /var/lib/sohub/{issuer.pem,audit.key,push.pem})"
"""+check_keys+"""
unlink /var/lib/sohub/audit.key
if bash forge-keys.sh 2>/dev/null; then exit 1; fi
test ! -e /var/lib/sohub/audit.key
echo 'Initial key setup, second startup and missing key refusal passed.'
"""],check=True,timeout=40)
        path=release['stage'](rev)
        mounts=[]
        for part in release['PARTS']:
            mounts.extend(['--mount',f'type=bind,source={path/part},target=/opt/sohub/{part},readonly'])
        sp.run([*args,*mounts,label,'-ec',r"""
test ! -w src
php -r 'require "vendor/autoload.php"; exit(class_exists("Sowapps\\SoHub\\Http\\Web") ? 0 : 1);'
echo 'Application autoload from a committed read-only release passed.'
"""],check=True,timeout=20)
    finally:
        if deploy['image_id'](label):
            sp.run(['docker','image','rm',label],check=True,timeout=30)


if __name__=='__main__':
    os.umask(0o077)
    os.chdir(root)
    for key in ('DOCKER_CONTEXT','DOCKER_CERT_PATH','DOCKER_TLS','DOCKER_TLS_VERIFY'):
        os.environ.pop(key,None)
    os.environ.update(DOCKER_HOST='unix:///run/user/%s/docker.sock'%os.getuid(),
                      BUILDX_CONFIG=str(release['PRIVATE']/'buildx'),COMPOSE_DISABLE_ENV_FILE='1')
    if 'rootless' not in deploy['read']('docker','info','--format','{{.SecurityOptions}}'):
        sys.exit('Expected the Forge rootless engine.')
    if sys.argv[1:]==['runtime']:
        sp.run([sys.executable,'-IB','scripts/dev/authority.py','--hook','qualification'],check=True)
        fresh()
    elif sys.argv[1:]==['keys']:
        deploy['compose']('exec','-T','--user','www-data','sohub','bash','-ec',check_keys,timeout=20)
    else:
        sys.exit('Usage: qualify.py runtime|keys')
