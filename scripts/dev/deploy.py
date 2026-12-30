#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Fixed-project Forge deployment, code-only switching and compatible rollback."""
import fcntl
from contextlib import contextmanager
import http.client
import json
import os
from pathlib import Path
import re
import runpy
import subprocess as sp
import sys
import tempfile
import threading
import time

release = runpy.run_path(str(Path(__file__).with_name('release.py')))
ROOT, PRIVATE = release['ROOT'], release['PRIVATE']
STATE = PRIVATE/'releases.json'
BASE = 'sowapps/sohub-web5-php:8.5'
APP = ('sohub','worker','relay')
INFRA = ('database','gateway','hub')
COMPOSE = ['docker','compose','--project-name','sohub','--file','docker/compose.forge.yaml',
           '--env-file','local/forge/instance.env']
LABEL = 'com.sowapps.sohub.revision'


def require(ok, message):
    if not ok:
        raise ValueError(message)


def read(*args):
    return sp.check_output(args,cwd=ROOT,timeout=20,text=True).strip()


def compose(*args,timeout=150):
    sp.run([*COMPOSE,*args],cwd=ROOT,timeout=timeout,check=True)


def image_id(name):
    result=sp.run(['docker','image','inspect','--format','{{.Id}}',name],text=True,
                  capture_output=True,timeout=15)
    return result.stdout.strip() if not result.returncode else None


def inspect(*services):
    ids=read(*COMPOSE,'ps','--all','-q',*services).splitlines()
    if not ids:
        return {}
    # Do not retrieve environment variables or command arguments.
    fmt='{{.Id}} {{.Image}} {{.State.Running}} {{.RestartCount}} {{.State.StartedAt}}'
    for key in ('com.docker.compose.service',LABEL,'org.opencontainers.image.revision'):
        fmt+=' {{or (index .Config.Labels "'+key+'") "-"}}'
    fmt+=' {{json .Mounts}}'
    rows={}
    for line in read('docker','inspect','--format',fmt,*ids).splitlines():
        cid,image,live,restarts,started,service,revision,legacy,mounts=line.split(' ',8)
        require(service in services and service not in rows,'Ambiguous service.')
        rows[service]=dict(id=cid,image=image,live=live=='true',restarts=restarts,started=started,
                           revision=revision,legacy=legacy,mounts=json.loads(mounts))
    return rows


def signature(rows, names):
    return {key:(rows[key]['id'],rows[key]['started']) for key in names if key in rows}


def tag(runtime):
    return 'sowapps/forge-sohub:runtime-'+runtime


def build(revision,key):
    archive=release['git']('archive',revision,'--',*release['BUILD'])
    sp.run(['docker','build','-f','docker/Dockerfile','--target','forge','--build-arg','PHP_IMAGE='+BASE,
            '--label','com.sowapps.sohub.runtime='+key,'--tag',tag(key),'-'],input=archive,check=True,timeout=1200)
    return image_id(tag(key))


def configure(item):
    path=release['stage'](item['revision'])
    require(image_id(tag(item['runtime']))==item['image'],'Runtime image changed or unavailable.')
    os.environ.update(SOHUB_RUNTIME=tag(item['runtime']),SOHUB_RELEASE=str(path),SOHUB_REVISION=item['revision'])


def mounted(rows,item,services=APP):
    require(set(rows)==set(services),'Missing application service.')
    for service in services:
        row=rows[service]
        require(row['live'] and row['revision']==item['revision'] and row['image']==item['image'],
                'Runtime or release mismatch for '+service)
        mounts={m['Destination']:m for m in row['mounts']}
        for part in release['PARTS']:
            entry=mounts.get('/opt/sohub/'+part,{})
            require(entry.get('Type')=='bind' and entry.get('RW') is False and
                    entry.get('Source')==str(PRIVATE/'releases'/item['revision']/part),
                    'Incorrect release mount for '+service)


def gateway():
    conn=http.client.HTTPConnection('127.0.0.1',8101,timeout=1)
    try:
        conn.request('GET','/app/manifest.webmanifest',headers={'Host':'sohub.forge.sowapps.com','X-Forwarded-Proto':'https'})
        response=conn.getresponse()
        return response.status==200 and response.getheader('Content-Type','').startswith('application/manifest+json')
    except (OSError,http.client.HTTPException):
        return False
    finally:
        conn.close()


class Monitor:
    def __init__(self):
        self.done=threading.Event()
        self.thread=threading.Thread(target=self.sample,daemon=True)
        self.seconds=0
        self.failures=0

    def sample(self):
        failed=None
        while not self.done.is_set():
            start=time.monotonic()
            if not gateway():
                if failed is None:
                    failed=start
                self.failures+=1
            elif failed is not None:
                self.seconds+=time.monotonic()-failed
                failed=None
            self.done.wait(.25)
        if failed is not None:
            self.seconds+=time.monotonic()-failed

    def stop(self):
        self.done.set()
        self.thread.join()


def verify(item):
    first=inspect(*APP)
    mounted(first,item)
    compose('exec','-T','--user','www-data','sohub','php','scripts/health.php')
    for _ in range(32):
        if gateway():
            break
        time.sleep(.25)
    else:
        raise ValueError('Gateway unavailable.')
    with (ROOT/'scripts/dev/live-check.php').open('rb') as probe:
        sp.run([*COMPOSE,'exec','-T','--user','www-data','sohub','php'],stdin=probe,check=True,timeout=20)
    last=inspect(*APP)
    mounted(last,item)
    require(signature(first,APP)==signature(last,APP),'Application process restarted during checks.')
    print('Serving',item['revision'],'on',*APP,flush=True)


def transition(old,new):
    if not old:
        return 'setup'
    if old['runtime']!=new['runtime']:
        return 'runtime'
    if not release['compatible'](old['revision'],new['revision'],['database']):
        return 'schema'
    if not release['compatible'](old['stack'],new['stack'],release['STACK']):
        return 'stack'
    return 'code'


def gateway_directory():
    # Only this child directory crosses the read-only gateway mount.
    directory = PRIVATE/'gateway-public'
    directory.mkdir(exist_ok=True)
    require(not directory.is_symlink() and directory.is_dir() and directory.stat().st_uid == os.getuid(),
            'Invalid gateway directory.')
    for path in directory.iterdir():
        require(not path.is_symlink() and path.is_file() and path.stat().st_nlink == 1, 'Unexpected gateway file.')
        if path.name not in ('assetlinks.json','maintenance.html'):
            require(re.fullmatch(r'update-[0-9]+',path.name) and not path.stat().st_size, 'Unexpected gateway file.')
    directory.chmod(0o755)
    return directory


def publish_gateway():
    android = runpy.run_path(str(ROOT/'scripts/dev/android-check.py'))
    compose_file = (ROOT/'docker/compose.forge.yaml').read_text()
    matches = re.findall(r'^ +SOHUB_ANDROID_CERT: "([0-9A-F:]+)"$',compose_file,re.M)
    require(len(matches) == 1, 'Expected one pinned public Android certificate.')
    association = android['association'](matches[0])
    directory = gateway_directory()
    for name, data in [('assetlinks.json',json.dumps(association).encode()),
                       ('maintenance.html',(ROOT/'docker/maintenance.html').read_bytes())]:
        target = directory/name
        with tempfile.NamedTemporaryFile(dir=directory,delete=False) as pending:
            pending.write(data)
        os.chmod(pending.name,0o444)
        os.replace(pending.name,target)


@contextmanager
def updating():
    # Expiry also works if a killed deployer never enters the finally block.
    directory = gateway_directory()
    window = int(time.time()) // 100
    active = []
    try:
        for index in range(window, window+3):
            marker = directory/('update-'+str(index))
            marker.touch()
            marker.chmod(0o444)
            active.append(marker)
        yield
    finally:
        for marker in active:
            marker.unlink(missing_ok=True)


def switch(item,mode,phases=None,*,recover=False):
    configure(item)
    with updating():
        replace_services(item,mode,phases,recover)
        verify(item)


def replace_services(item,mode,phases,recover):
    if mode=='code':
        # Compose waits for all replacements before starting the group. Keep
        # the serving container out of the background processes' stop window.
        background=('worker','relay')
        web=('sohub',)
        groups=(web,background) if recover else (background,web)
        for services in groups:
            started=time.monotonic()
            ok=False
            try:
                compose('up','-d','--no-build','--pull','never','--no-deps','--wait',*services)
                if services==background and not recover:
                    mounted(inspect(*services),item,services)
                ok=True
            finally:
                if phases is not None:
                    phases.append(dict(services=services,recover=recover,ok=ok,
                                       seconds=round(time.monotonic()-started,3)))
    else:
        compose('up','-d','--wait','database')
        compose('stop',*APP)
        compose('run','--rm','--no-deps','-T','setup')
        compose('run','--rm','--no-deps','-T','setup','php','scripts/migrate.php')
        compose('up','-d','--no-build','--wait',*APP,'gateway','hub')


def save(current,previous,interrupted=False):
    pending=STATE.with_suffix('.next')
    record=dict(current=current,previous=previous)
    if interrupted:
        record['recover']=True
    pending.write_text(json.dumps(record)+'\n')
    os.replace(pending,STATE)


def deliver(old,item,mode,built,rollback=False):
    infrastructure=inspect(*INFRA)
    before=signature(infrastructure,INFRA)
    if mode!='code':
        configure(item)
        publish_gateway()
        # Install the fallback before stopping the application, including on the first upgrade.
        options = ('--force-recreate',) if old and not release['compatible'](
            old['stack'],item['stack'],['docker/nginx.conf']) else ()
        compose('up','-d','--no-deps','--wait',*options,'gateway')
        # Check the real read-only mount as the gateway user before taking down the application.
        for name in ('maintenance.html','assetlinks.json'):
            compose('exec','-T','gateway','test','-r','/var/lib/sohub-public/'+name)
    if mode=='code':
        require(len(before)==len(INFRA) and all(row['live'] for row in infrastructure.values()),
                'Infrastructure unavailable. Check status first.')
        configure(old)
        configure(item)
        prior=json.loads(STATE.read_text()).get('previous') if STATE.exists() else None
        save(old,prior,interrupted=True)
    result=dict(mode=mode,revision=item['revision'],built=built,rollback=rollback,ok=False,phases=[])
    monitor=Monitor()
    started=time.monotonic()
    monitor.thread.start()
    try:
        try:
            switch(item,mode,result['phases'])
            if mode=='code':
                require(before==signature(inspect(*INFRA),INFRA),'Unexpected infrastructure replacement.')
        except Exception:
            if mode=='code':
                print('Release check failed. Restoring previous compatible code.',flush=True)
                switch(old,'code',result['phases'],recover=True)
                save(old,prior)
                result['restored']=True
            raise
        save(item,old if mode=='code' else None)
        result['ok']=True
    finally:
        monitor.stop()
        result.update(seconds=round(time.monotonic()-started,3),gateway_failures=monitor.failures,
                      sampled_outage=round(monitor.seconds,3),infrastructure_changed=before!=signature(inspect(*INFRA),INFRA))
        with (PRIVATE/'deployments.jsonl').open('a') as log:
            print(json.dumps(result),file=log)
        print(json.dumps(result),flush=True)


def previous(rows,revision,base):
    if not rows:
        return None
    require(set(rows)==set(APP),'Incomplete original installation.')
    current=rows['sohub']
    old=release['sha'](current['legacy'])
    require(all(row['image']==current['image'] and row['legacy']==old and row['revision']=='-' for row in rows.values()),
            'Missing or inconsistent original release metadata.')
    # The migration to bind mounts may change Compose itself, never the gateway or database recipe.
    require(release['compatible'](old,revision,release['STACK'][1:]),'Infrastructure changed during adoption.')
    layers='{{json .RootFS.Layers}}'
    base_layers=json.loads(read('docker','image','inspect','--format',layers,base))
    prior_layers=json.loads(read('docker','image','inspect','--format',layers,current['image']))
    require(base_layers and prior_layers[:len(base_layers)]==base_layers,'Base image changed during adoption.')
    return dict(revision=old,stack=revision,image=current['image'],runtime=release['runtime'](old,base))


def run(action):
    revision=release['head']()
    release['tracked']()
    state=json.loads(STATE.read_text()) if STATE.exists() else {}
    old=state.get('current')
    if state.get('recover'):
        require(action=='rollback','Interrupted code switch. Check status and use rollback.')
        require(release['compatible'](old['stack'],revision,release['STACK']),
                'Restore the delivery configuration before resuming.')
        switch(old,'code',recover=True)
        save(old,state.get('previous'))
        print('Recovered previous verified code.')
        return
    if action=='revision':
        require(old,'No mounted release recorded.')
        configure(old)
        verify(old)
        return
    if action=='install':
        require(old,'Start the application first.')
        configure(old)
        compose('run','--rm','--no-deps','-T','setup','php','scripts/install.php')
        return
    base=image_id(BASE)
    require(base,'Prepare the Forge PHP base first.')
    key=release['runtime'](revision,base)
    if action=='build':
        if not image_id(tag(key)):
            build(revision,key)
        print('Runtime',key)
        return
    rows=inspect(*APP)
    if not old:
        old=previous(rows,revision,base)
    if old and action in ('deploy','rollback','check-rollback'):
        require(all(row['live'] for row in rows.values()),'A service is stopped. Use start.')
        if state:
            mounted(rows,old)
    if action in ('rollback','check-rollback'):
        item=state.get('previous')
        require(item and transition(old,item)=='code' and release['compatible'](item['stack'],revision,release['STACK']),
                'No compatible previous release.')
    else:
        item=dict(revision=revision,stack=revision,runtime=key)
    if action=='check-rollback':
        configure(item)
        compose('run','--rm','--no-deps','-T','--pull','never','relay','php','scripts/health.php')
        print('Previous release health passed',item['revision'])
        return
    mode=transition(old,item)
    print('Release path',mode,'runtime',key[:12],flush=True)
    if action=='plan':
        print('Reusable runtime:',bool((old and old['runtime']==key) or image_id(tag(key))))
        return
    require(mode=='code' or action=='start','Runtime, schema or infrastructure change requires start.')
    if old and not state:
        release['stage'](old['revision'])
        sp.run(['docker','image','tag',old['image'],tag(old['runtime'])],check=True)
    if old and old['revision']==item['revision'] and state and action!='start':
        configure(old)
        verify(old)
        print('Already serving the selected revision.')
        return
    built=False
    if action!='rollback':
        image=image_id(tag(key))
        if not image:
            require(action=='start','Runtime image missing. Use start.')
            image=build(revision,key)
            built=True
        require(image and (mode!='code' or old['image']==image),'Code-only delivery cannot replace the runtime.')
        item['image']=image
    if action=='start' and mode=='code':
        services=inspect(*APP,*INFRA)
        if len(services)!=len(APP+INFRA) or any(not row['live'] for row in services.values()):
            mode='setup'
    if action=='start' and mode=='code' and old==item:
        configure(old)
        publish_gateway()
        compose('up','-d','--no-build','--wait','database',*APP,'gateway','hub')
        verify(old)
        return
    deliver(old,item,mode,built,action=='rollback')


if __name__=='__main__':
    os.umask(0o077)
    os.chdir(ROOT)
    try:
        action,=sys.argv[1:]
        require(action in ('plan','revision','check-rollback','build','start','install','deploy','rollback'),'Invalid action.')
        require(os.environ.get('DOCKER_HOST')=='unix:///run/user/%s/docker.sock'%os.getuid()
                and 'rootless' in read('docker','info','--format','{{.SecurityOptions}}'),'Use the Forge launcher.')
        if action in ('start','install','deploy','rollback','check-rollback'):
            sp.run([sys.executable,'-IB','scripts/dev/authority.py','--hook','deploy'],check=True)
        with (PRIVATE/'delivery.lock').open('a') as lock:
            fcntl.flock(lock,fcntl.LOCK_EX|fcntl.LOCK_NB)
            run(action)
    except (ValueError,KeyError,OSError,sp.SubprocessError) as error:
        sys.exit('Forge delivery stopped. '+str(error))
