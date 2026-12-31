# @author Florent HAZARD <f.hazard@sowapps.com>
"""Exercise real Git snapshots and simulated service changes without a Docker daemon."""
import contextlib
import json
from pathlib import Path
import runpy
import subprocess as sp
import tempfile
from unittest.mock import Mock, call, patch

dev=Path(__file__).resolve().parents[1]/'scripts/dev'
deploy=runpy.run_path(str(dev/'deploy.py'))
release=deploy['release']
main=deploy['run'].__globals__


# A script that the host runs inside the service must be part of the release. The reopening of a session once was not.
import re
called = {name for path in dev.glob('*.py') for name in re.findall(r"\*compose, ?'php', ?'(scripts/[\w-]+\.php)'", path.read_text())}
assert {'scripts/delivery-wake.php','scripts/reopen.php','scripts/resume.php'} <= called
assert (called | {'scripts/workstation.php'}) <= set(release['SCRIPTS']), called-set(release['SCRIPTS'])


@contextlib.contextmanager
def refused():
    try:
        yield
    except ValueError:
        return
    raise AssertionError('Expected a refusal')


with tempfile.TemporaryDirectory() as work:
    root=Path(work)
    private=root/'local/forge'
    private.mkdir(parents=True)
    def git(*args):
        return sp.check_output(['git','-c','user.name=Fixture','-c','user.email=test@example.org',
                                *args],cwd=root,text=True).strip()

    def commit():
        git('add','--','src','web','scripts','public','database','docker','composer.json','composer.lock')
        git('commit','-qm','Exercise release')
        return git('rev-parse','HEAD')

    git('init','-q')
    for name in (*release['SCRIPTS'], *release['STACK'], *release['BUILD'],
                 'src/service.php','scripts/dev/private.py','database/001_base.sql','public/index.php','web/app.js'):
        path=root/name
        path.parent.mkdir(exist_ok=True,parents=True)
        path.write_text('first')
    lease=root/'scripts/lease.php'
    lease.unlink()
    first=commit()
    lease.write_text('continuation')
    (root/'web/app.js').write_text('second')
    second=commit()
    (root/'web/app.js').write_text('unfinished')
    (root/'local/private').write_text('secret')
    with patch.dict(release['stage'].__globals__,ROOT=root,PRIVATE=private):
        stage=release['stage']
        assert not (stage(first)/'scripts/lease.php').exists()
        folder=stage(second)
        assert (folder/'scripts/lease.php').read_text()=='continuation'
        assert (folder/'web/app.js').read_text()=='second'
        assert not (folder/'scripts/dev').exists() and not (folder/'local').exists()
        assert stage(second)==folder
        (folder/'web/extra').write_text('unexpected')
        with refused(): stage(second)
        (folder/'web/extra').unlink()
        (folder/'web/link').symlink_to(root/'local/private')
        with refused(): stage(second)
        (folder/'web/link').unlink()
        assert (stage(first)/'web/app.js').read_text()=='first'
        assert release['runtime'](first,'base')==release['runtime'](second,'base')
        assert release['runtime'](first,'base')!=release['runtime'](first,'other')
        (root/'composer.lock').write_text('changed')
        with refused(): release['tracked']()
        third=commit()
        assert release['runtime'](third,'base')!=release['runtime'](first,'base')
        (root/'database/002_new.sql').write_text('addition')
        fourth=commit()
        (root/'web/bad').symlink_to('../composer.json')
        with refused(): stage(commit())
        old=dict(revision=first,stack=first,runtime='a',image='runtime')
        new=dict(old,revision=second,stack=second)
        choose=deploy['transition']
        assert choose(old,new)=='code' and choose(new,old)=='code'
        assert choose(new,dict(old,revision=third,runtime='b'))=='runtime'
        assert choose(new,dict(old,revision=fourth))=='schema'
        assert choose(dict(old,revision=fourth),new)=='schema'
        assert choose(None,new)=='setup'
        print('Committed files, private exclusions, drift, symlinks, runtime reuse and migration boundary passed.')

    # The source archive has no .git. Use the same disposable repository
    # for the gateway's committed inputs as for the service snapshots above.
    release['git'].__globals__['ROOT'] = root
    up=('up','-d','--no-build','--pull','never','--no-deps','--wait')
    background=call(*up,'worker','relay')
    web=call(*up,'sohub')
    mounts=[dict(Destination='/opt/sohub/'+part,Type='bind',RW=False,
                 Source=str(private/'releases'/second/part)) for part in release['PARTS']]
    rows={s:dict(live=True,revision=second,image=new['image'],mounts=mounts) for s in ('worker','relay')}
    with patch.dict(main,PRIVATE=private,compose=Mock(),verify=Mock(),configure=Mock(),
                    inspect=Mock(return_value=rows)):
        phases=[]
        deploy['switch'](new,'code',phases)
        assert main['compose'].call_args_list==[background,web]
        main['inspect'].assert_called_once_with('worker','relay')
        main['verify'].assert_called_once_with(new)
        assert [p['services'] for p in phases]==[('worker','relay'),('sohub',)]
        assert all(p['ok'] and not p['recover'] and p['seconds']>=0 for p in phases)
        main['compose'].reset_mock()
        main['verify'].reset_mock()
        rows['worker']['revision']=first
        with refused(): deploy['switch'](new,'code',phases)
        assert main['compose'].call_args_list==[background] and not main['verify'].called
        assert not phases[-1]['ok'] and phases[-1]['services']==('worker','relay')
        main['compose'].reset_mock()
        deploy['switch'](old,'code',phases,recover=True)
        assert main['compose'].call_args_list==[web,background]
        assert all(p['recover'] and p['ok'] for p in phases[-2:])
        main['verify'].assert_called_once_with(old)
    infrastructure={s:dict(id=s,started='original',live=True) for s in deploy['INFRA']}
    for service in deploy['INFRA']:
        with patch.dict(infrastructure[service],live=False), patch.dict(main,
                inspect=Mock(return_value=infrastructure),save=Mock(),switch=Mock()):
            with refused(): main['deliver'](old,new,'code',False)
            main['save'].assert_not_called()
            main['switch'].assert_not_called()
    # Fail the web cutover after the background revision is verified. Record
    # both halves of recovery even when the switch does not finish.
    trial=private/'trial'
    trial.mkdir()
    rows['worker']['revision']=second
    with patch.dict(main,PRIVATE=trial,STATE=trial/'state.json',configure=Mock(),
                    inspect=lambda *names: infrastructure if names==deploy['INFRA'] else rows,
                    gateway=Mock(return_value=True),verify=Mock(),
                    compose=Mock(side_effect=[None,ValueError('web unavailable'),None,None])):
        for mount in mounts:
            mount['Source']=str(trial/Path(mount['Source']).relative_to(private))
        with refused(): main['deliver'](old,new,'code',False)
        assert main['compose'].call_args_list==[background,web,web,background]
        main['verify'].assert_called_once_with(old)
        assert json.loads(main['STATE'].read_text())==dict(current=old,previous=None)
        failure=json.loads((trial/'deployments.jsonl').read_text())
        assert not failure['ok'] and failure['restored']
        assert [(p['services'],p['recover'],p['ok']) for p in failure['phases']]==[
            (['worker','relay'],False,True),(['sohub'],False,False),
            (['sohub'],True,True),(['worker','relay'],True,True)]
    print('Isolated background switch, stale worker refusal and web-first recovery passed.')
    with patch.dict(main,PRIVATE=private,STATE=private/'state.json',inspect=Mock(return_value=infrastructure),
                    gateway=Mock(return_value=True),configure=Mock(),switch=Mock()):
        main['configure'].side_effect=ValueError('previous unavailable')
        with refused(): main['deliver'](old,new,'code',False)
        assert not main['switch'].called and not main['STATE'].exists()
        main['configure'].side_effect=None
        main['switch'].side_effect=[ValueError('health failed'),None]
        with refused(): main['deliver'](old,new,'code',False)
        assert main['switch'].call_args_list==[call(new,'code',[]),call(old,'code',[],recover=True)]
        assert json.loads(main['STATE'].read_text())['current']==old
        main['switch'].side_effect=None
        main['deliver'](old,new,'code',False)
        assert json.loads(main['STATE'].read_text())==dict(current=new,previous=old)
        main['deliver'](new,old,'code',False,True)
        assert json.loads(main['STATE'].read_text())==dict(current=old,previous=new)
        metrics=[json.loads(line) for line in (private/'deployments.jsonl').read_text().splitlines()]
        assert not metrics[0]['ok'] and metrics[0]['restored'] and metrics[2]['rollback']
        assert all(not m['built'] and not m['infrastructure_changed'] for m in metrics)
        main['switch'].side_effect=[ValueError('bad release'),ValueError('restore interrupted')]
        with refused(): main['deliver'](old,new,'code',False)
        assert json.loads(main['STATE'].read_text())==dict(current=old,previous=new,recover=True)
        main['switch'].side_effect=None
        with patch.dict(main['release'],tracked=Mock(),head=Mock(return_value=second),compatible=Mock(return_value=True)):
            with refused(): main['run']('deploy')
            main['run']('rollback')
        main['switch'].assert_called_with(old,'code',recover=True)
        assert json.loads(main['STATE'].read_text())==dict(current=old,previous=new)
    print('Targeted deployment, failed verification recovery, explicit rollback and timings passed.')
