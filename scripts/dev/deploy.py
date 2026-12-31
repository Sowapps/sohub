#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Fixed-project Forge deployment, code-only switching and compatible rollback."""
import fcntl
import hashlib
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


def compose(*args,timeout=150,env=None):
    sp.run([*COMPOSE,*args],cwd=ROOT,timeout=timeout,check=True,env=env)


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


def check_release(row,item,service):
    require(row['revision']==item['revision'] and row['image']==item['image'],
            'Runtime or release mismatch for '+service)
    mounts={m['Destination']:m for m in row['mounts']}
    for part in release['PARTS']:
        entry=mounts.get('/opt/sohub/'+part,{})
        require(entry.get('Type')=='bind' and entry.get('RW') is False and
                entry.get('Source')==str(PRIVATE/'releases'/item['revision']/part),
                'Incorrect release mount for '+service)


def mounted(rows,item,services=APP):
    require(set(rows)==set(services),'Missing application service.')
    for service in services:
        require(rows[service]['live'],'Stopped application service: '+service)
        check_release(rows[service],item,service)


def gateway():
    conn=http.client.HTTPConnection('127.0.0.1',8101,timeout=1)
    try:
        conn.request('GET','/app/manifest.webmanifest',headers={'Host':'sohub.forge.sowapps.com','X-Forwarded-Proto':'https'})
        response=conn.getresponse()
        if response.status!=200 or response.getheader('Content-Type','').split(';')[0]!='application/manifest+json':
            return False
        # Match the SH page's recovery condition, including the application identity.
        data=response.read(16385)
        if len(data)>16384:
            return False
        manifest=json.loads(data.decode('utf-8'))
        return isinstance(manifest,dict) and manifest.get('id')=='/app/' and manifest.get('start_url')=='/app/'
    except (OSError,http.client.HTTPException,ValueError,RecursionError):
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


def gateway_files():
    android = runpy.run_path(str(ROOT/'scripts/dev/android-check.py'))
    compose_file = (ROOT/'docker/compose.forge.yaml').read_text()
    matches = re.findall(r'^ +SOHUB_ANDROID_CERT: "([0-9A-F:]+)"$',compose_file,re.M)
    require(len(matches) == 1, 'Expected one pinned public Android certificate.')
    association = android['association'](matches[0])
    # Never follow a checkout link or copy a local setting into a public mount.
    return {'nginx.conf':release['git']('show','HEAD:docker/nginx.conf'),
            'public/maintenance.html':release['git']('show','HEAD:docker/maintenance.html'),
            'public/assetlinks.json':json.dumps(association).encode()}


def check_gateway_files(directory,files):
    public = directory/'public'
    for folder,mode in ((directory,0o700),(public,0o755)):
        require(not folder.is_symlink() and folder.is_dir() and folder.stat().st_uid==os.getuid()
                and folder.stat().st_mode & 0o777==mode,'Invalid gateway directory.')
    require(set(directory.iterdir())=={directory/'nginx.conf',public},'Unexpected gateway entry.')
    for name,data in files.items():
        path=directory/name
        require(not path.is_symlink() and path.is_file() and path.stat().st_uid==os.getuid() and path.stat().st_nlink==1
                and path.stat().st_mode & 0o777==0o444 and path.read_bytes()==data,
                'Gateway candidate changed or unreadable: '+name)
    for path in public.iterdir():
        if 'public/'+path.name not in files:
            require(re.fullmatch(r'update-[0-9]+|migration',path.name) and not path.is_symlink() and path.is_file()
                    and path.stat().st_nlink==1 and not path.stat().st_size,'Unexpected gateway file.')


def gateway_path(files):
    digest=hashlib.sha256()
    for name,data in sorted(files.items()):
        digest.update(name.encode()+hashlib.sha256(data).digest())
    return PRIVATE/'gateways'/digest.hexdigest()


def gateway_directory():
    # One immutable set per config and public asset combination. Code-only deployments
    # still mark the same live public directory. A rejected candidate cannot mutate it.
    files=gateway_files()
    directory=gateway_path(files)
    store=directory.parent
    store.mkdir(mode=0o700,exist_ok=True)
    require(not store.is_symlink() and store.is_dir() and store.stat().st_uid==os.getuid()
            and not store.stat().st_mode & 0o077,'Expected a private gateway store.')
    if not directory.exists() and not directory.is_symlink():
        with tempfile.TemporaryDirectory(dir=store) as temporary:
            candidate=Path(temporary)
            (candidate/'public').mkdir()
            for name,data in files.items():
                path=candidate/name
                path.write_bytes(data)
                path.chmod(0o444)
            (candidate/'public').chmod(0o755)
            check_gateway_files(candidate,files)
            candidate.rename(directory)
    check_gateway_files(directory,files)
    return directory


def preflight_gateway():
    # Same image, UID, tmpfs and bind sources as gateway. No network, ports,
    # image store, application services or database credentials in the check.
    directory=gateway_directory()
    compose('run','--rm','--no-deps','--pull','never','-T','gateway-check',
            env=os.environ | {'SOHUB_GATEWAY':str(directory)})
    require(gateway_directory()==directory,'Gateway inputs changed during preflight.')
    os.environ['SOHUB_GATEWAY']=str(directory)


@contextmanager
def updating():
    # Expiry also works if a killed deployer never enters the finally block.
    directory = gateway_directory()/'public'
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
    require(mode=='code','Use the migration journal for a full switch.')
    configure(item)
    with updating():
        replace_services(item,phases,recover)
        verify(item)


def replace_services(item,phases,recover):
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


def save(current,previous,interrupted=False,*,migration=None):
    pending=STATE.with_suffix('.next')
    record=dict(current=current,previous=previous)
    if interrupted:
        record['recover']=True
    if migration:
        record['migration']=migration
    pending.write_text(json.dumps(record)+'\n')
    os.replace(pending,STATE)


def gateway_mounted(row,directory):
    if not row:
        return False
    mounts={m['Destination']:m for m in row['mounts']}
    for destination,name in (('/etc/nginx/nginx.conf','nginx.conf'),('/var/lib/sohub-public','public')):
        entry=mounts.get(destination,{})
        if entry.get('Type')!='bind' or entry.get('RW') is not False or entry.get('Source')!=str(directory/name):
            return False
    return True


def gateway_serving(directory):
    row=inspect('gateway').get('gateway')
    return gateway_mounted(row,directory) and row['live']


def check_gateway_identity(row,directory,journal):
    if row and not gateway_mounted(row,directory):
        require(journal['stage']=='prepared' and row['id']==journal.get('origin_gateway'),
                'Unexpected gateway during migration.')


def ensure_migration_gateway(old,item,directory,journal):
    # Recheck the actual mounts after an uncertain Compose receipt. Never
    # replace an already serving candidate just because old.stack differs.
    row=inspect('gateway').get('gateway')
    check_gateway_identity(row,directory,journal)
    if gateway_mounted(row,directory):
        if journal['stage']=='prepared' and row['id']==journal.get('origin_gateway'):
            # Compose can also change the gateway recipe without changing
            # either bind source. Reconcile only the recorded original.
            compose('up','-d','--no-deps','--wait','gateway')
        elif not row['live']:
            compose('up','-d','--no-deps','--no-recreate','--wait','gateway')
    else:
        options = ('--force-recreate',) if old and not release['compatible'](
            old['stack'],item['stack'],['docker/nginx.conf']) else ()
        compose('up','-d','--no-deps','--wait',*options,'gateway')
    require(gateway_serving(directory),'Unexpected gateway mounts.')
    for path in ('/etc/nginx/nginx.conf','/var/lib/sohub-public/maintenance.html','/var/lib/sohub-public/assetlinks.json'):
        compose('exec','-T','gateway','test','-r',path)


def migration_database(expected,rows=None):
    database=(inspect('database') if rows is None else rows).get('database')
    require(database and database['id']==expected,'Migration database changed or missing.')
    return database['live']


def check_migration_apps(rows,old,item,stage):
    # An interrupted Compose up can leave a mixture of stopped originals
    # and target containers. Only the target may already be running then.
    for service in APP:
        row=rows.get(service)
        if not row:
            continue
        if stage=='started' or (stage=='migrated' and row['revision']==item['revision']
                                and row['image']==item['image']):
            check_release(row,item,service)
            continue
        require(old and (not row['live'] or stage in ('prepared','gateway','database')),
                'Unexpected application service during migration: '+service)
        if old.get('legacy') and row['revision']=='-':
            require(row['legacy']==old['revision'] and row['image']==old['image'],
                    'Unexpected original service during adoption: '+service)
        else:
            check_release(row,old,service)


def check_migration_resume(old,item,journal):
    # Refuse drift before staging files, launching preflight, touching the
    # marker or repairing a different service. Include stopped containers.
    rows=inspect(*APP,'gateway','database')
    check_migration_apps(rows,old,item,journal['stage'])
    if journal['stage'] not in ('prepared','gateway'):
        migration_database(journal['database'],rows)
    check_gateway_identity(rows.get('gateway'),gateway_path(gateway_files()),journal)


def migrate(old,item,mode,journal,prior):
    configure(item)
    preflight_gateway()
    directory=Path(os.environ['SOHUB_GATEWAY'])
    marker=directory/'public/migration'

    def checkpoint(stage):
        journal['stage']=stage
        save(old,prior,migration=journal)
        print('Migration checkpoint',stage,flush=True)

    if journal is None:
        require(not marker.exists(),'Unexpected migration marker. Check the release record.')
        journal=dict(target=item,mode=mode)
        check_migration_apps(inspect(*APP),old,item,'prepared')
        origin=inspect('gateway').get('gateway')
        if origin:
            journal['origin_gateway']=origin['id']
        checkpoint('prepared')
    ensure_migration_gateway(old,item,directory,journal)
    marker.touch()
    marker.chmod(0o444)
    if journal['stage']=='prepared':
        checkpoint('gateway')
    if journal['stage']=='gateway':
        compose('up','-d','--wait','database')
        journal['database']=inspect('database')['database']['id']
        checkpoint('database')
    if not migration_database(journal['database']):
        compose('up','-d','--no-recreate','--wait','database')
        require(migration_database(journal['database']),'Migration database stopped.')
    if journal['stage']=='database':
        require(gateway_serving(directory),'Gateway unavailable before stop.')
        check_migration_apps(inspect(*APP),old,item,'database')
        compose('stop',*APP)
        require(not any(row['live'] for row in inspect(*APP).values()),'Application still running.')
        checkpoint('stopped')
    # A stable name prevents racing a surviving setup container after SIGTERM.
    setup=('run','--rm','--no-deps','-T','--name','sohub-migration','setup')
    if journal['stage'] in ('stopped','keys'):
        check_migration_apps(inspect(*APP),old,item,journal['stage'])
        if journal['stage']=='stopped':
            compose(*setup)
            checkpoint('keys')
        # Migrations.apply checks the history under a transaction lock. A
        # lost commit receipt cannot cause an applied script to run again.
        compose(*setup,'php','scripts/migrate.php')
        checkpoint('migrated')
    else:
        # Validate the recorded schema against the current database, even
        # when only the application verification was interrupted.
        compose(*setup,'php','scripts/health.php')
    services=inspect(*APP,'hub')
    check_migration_apps(services,old,item,journal['stage'])
    if journal['stage']=='migrated' or any(not services.get(s,{}).get('live') for s in (*APP,'hub')):
        compose('up','-d','--no-deps','--no-build','--wait',*APP,'hub')
        mounted(inspect(*APP),item)
        checkpoint('started')
    verify(item)
    require(migration_database(journal['database']),'Migration database stopped during verification.')
    require(gateway_serving(directory),'Gateway changed during migration.')
    marker.unlink()


def deliver(old,item,mode,built,rollback=False,*,journal=None):
    infrastructure=inspect(*INFRA)
    before=signature(infrastructure,INFRA)
    prior=json.loads(STATE.read_text()).get('previous') if STATE.exists() else None
    if mode=='code':
        require(len(before)==len(INFRA) and all(row['live'] for row in infrastructure.values()),
                'Infrastructure unavailable. Check status first.')
        configure(old)
        configure(item)
        save(old,prior,interrupted=True)
    result=dict(mode=mode,revision=item['revision'],built=built,rollback=rollback,ok=False,phases=[])
    monitor=Monitor()
    started=time.monotonic()
    monitor.thread.start()
    try:
        try:
            if mode=='code':
                switch(item,mode,result['phases'])
                require(before==signature(inspect(*INFRA),INFRA),'Unexpected infrastructure replacement.')
            else:
                migrate(old,item,mode,journal,prior)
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
    return dict(revision=old,stack=revision,image=current['image'],runtime=release['runtime'](old,base),legacy=True)


def run(action):
    revision=release['head']()
    release['tracked']()
    state=json.loads(STATE.read_text()) if STATE.exists() else {}
    old=state.get('current')
    if 'migration' in state:
        journal=state['migration']
        require(isinstance(journal,dict) and not state.get('recover') and
                journal.get('mode') in ('setup','schema','runtime','stack') and
                journal.get('stage') in ('prepared','gateway','database','stopped','keys','migrated','started'),
                'Invalid migration record. Preserve the installation for inspection.')
        target=journal['target']
        require(isinstance(target,dict) and revision==target.get('revision')==target.get('stack'),
                'Interrupted migration. Restore the exact target revision before resuming.')
        require(action in ('plan','start'),'Interrupted migration. Check status and resume with start.')
        print('Interrupted migration',revision,'last checkpoint',journal['stage'],flush=True)
        if action=='plan':
            return
        base=image_id(BASE)
        require(base and target.get('image') and release['runtime'](revision,base)==target['runtime'],
                'Restore the original migration runtime before resuming.')
        check_migration_resume(old,target,journal)
        deliver(old,target,journal['mode'],False,journal=journal)
        return
    if action=='restart':
        require(not state.get('recover'),'Interrupted code switch. Check status and use rollback.')
        compose('restart',*APP)
        return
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
        preflight_gateway()
        compose('up','-d','--no-build','--wait','database',*APP,'gateway','hub')
        verify(old)
        return
    deliver(old,item,mode,built,action=='rollback')


if __name__=='__main__':
    os.umask(0o077)
    os.chdir(ROOT)
    try:
        action,=sys.argv[1:]
        require(action in ('plan','revision','check-rollback','build','start','restart','install','deploy','rollback'),'Invalid action.')
        require(os.environ.get('DOCKER_HOST')=='unix:///run/user/%s/docker.sock'%os.getuid()
                and 'rootless' in read('docker','info','--format','{{.SecurityOptions}}'),'Use the Forge launcher.')
        if action in ('start','restart','install','deploy','rollback','check-rollback'):
            sp.run([sys.executable,'-IB','scripts/dev/authority.py','--hook','deploy'],check=True)
        with (PRIVATE/'delivery.lock').open('a') as lock:
            fcntl.flock(lock,fcntl.LOCK_EX|fcntl.LOCK_NB)
            run(action)
    except (ValueError,KeyError,OSError,sp.SubprocessError) as error:
        sys.exit('Forge delivery stopped. '+str(error))
