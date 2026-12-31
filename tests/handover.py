#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Disposable two-holder exercise. No real service, client or remote is used."""
import json
import os
from pathlib import Path
import sys
import shutil
import subprocess as sp
import tempfile
import uuid


SOURCE = Path(__file__).resolve().parents[1]

old, new = str(uuid.uuid4()), str(uuid.uuid4())


def fixture(args, client='codex'):
    # Disposable client processes, never the installed account or interactive CLI.
    options = ['resume','--test',old] if client=='codex' else ['--session-id',new]
    script = 'import sys,subprocess;sys.exit(subprocess.call('+repr(list(args))+'))'
    return [str(Path(work)/client),'-c',script,*options]


def command(*args, expected=True, data='', env=None, native='codex'):
    call = sp.run(fixture(args,native) if native else args, cwd=root, input=data, text=True, capture_output=True,
                  env=base if env is None else env, timeout=15)
    assert (call.returncode == 0) == expected, (args, call.stderr)
    return call.stdout


def save(name, value):
    path = state/name
    path.write_text(value if isinstance(value, str) else json.dumps(value))
    path.chmod(0o600)


def track(*args, **kw):
    return command('python3', '-IB', 'scripts/dev/supervisor.py', *args, **kw)


def publish(ok=True, prior=None, outgoing=None):
    line = 'refs/heads/main %s refs/heads/main %s\n' % (outgoing or head, prior or '0'*40)
    command('scripts/dev/hooks/pre-push', expected=ok, data=line)


with tempfile.TemporaryDirectory() as work:
    root = Path(work)/'local-repo'
    root.mkdir()
    for name in ('codex','claude'):
        shutil.copy(sys.executable,Path(work)/name)
    base = dict(PATH=work+os.pathsep+os.environ['PATH'], HOME=work, CODEX_THREAD_ID=old,
                GIT_CONFIG_NOSYSTEM='1', GIT_TERMINAL_PROMPT='0')
    command('git', 'init', '-qb', 'main')
    command('git', 'config', 'user.name', 'Test')
    command('git', 'config', 'user.email', 'test@example.invalid')
    command('git','commit','-q','--allow-empty','-m','Earlier release')
    past = command('git','rev-parse','HEAD').strip()
    dev = root/'scripts/dev'
    dev.mkdir(parents=True)
    for name in ['adp.sh', 'authority.py', 'adp.py', 'supervisor.py']:
        shutil.copy(SOURCE/'scripts/dev'/name, dev)
    shutil.copytree(SOURCE/'scripts/dev/hooks', dev/'hooks')
    command('git', 'config', 'core.hooksPath', 'scripts/dev/hooks')
    command('git', 'config', 'sohub.supervisorRoot', str(root))
    (root/'.gitignore').write_text('/local/\n')
    state = root/'local/supervisor'
    command('scripts/dev/hooks/pre-commit', expected=False)
    command('scripts/dev/hooks/pre-push', expected=False)
    track('status', expected=False)
    command('git','config','--unset','sohub.supervisorRoot')
    command('scripts/dev/hooks/pre-commit')
    checkpoint = root/'notes/handover/AF.md'
    checkpoint.parent.mkdir(parents=True)
    checkpoint.write_text('Test transfer')
    app = root/'src/Http/Web.php'
    app.parent.mkdir(parents=True)
    app.write_text("    private const string VERSION = 'v1.1.0-r1';")
    command('git','add','scripts','notes','src')
    command('git','commit','-qm','Initial fixture')
    head = command('git','rev-parse','HEAD').strip()
    remote = Path(work)/'remote.git'
    command('git','init','-q','--bare',str(remote))
    command('git','remote','add','origin',str(remote))
    command('git','config','sohub.supervisorRoot',str(root))
    state.mkdir(parents=True, mode=0o700)
    save('holder','codex')
    save('thread',old)
    save('claude-thread',new)
    assert 'codex' in track('status')
    untouched = root/'untracked'
    untouched.write_text('keep')
    track('claude', expected=False)
    track('transfer','codex','claude','AF',expected=False)
    assert 'codex' in track('status')
    record = dict(plan='AF', version='v1.1.0-r1', base=head, approval='GO',
                  holder='codex', evidence='test only', transferTo='claude',
                  scope=['verify','publish','handover'], verified=head,
                  targetThread=new, readiness='both sessions checked',
                  review=dict(revision=head,alternative='a',observation='b',
                              independent='c',counterexample='d'))
    save('AF.pending.json',record)
    stub = Path(work)/'forge'
    stub.write_text('#!/bin/sh\necho "$@"\n')
    stub.chmod(0o700)
    isolated = {**base, 'PATH':str(work)+os.pathsep+os.environ['PATH']}
    for args in [('--open','AF'), ('codex','--status'), ('claude','--open','AF'), ('',)]:
        command('bash','scripts/dev/adp.sh',*args,expected=False,env=isolated)
    for args in [(), ('codex',), ('claude',)]:
        started = command('bash','scripts/dev/adp.sh',*args,env=isolated)
        assert started.split() == ['agent','start','ADP','--','python3','-IB','scripts/dev/adp.py',*args]
    command('python3','-IB','scripts/dev/adp.py','--open','AF',expected=False)
    assert (state/'AF.pending.json').exists() and not (state/'active.json').exists()
    track('open','AF')
    save('AF.pending.json',record)
    track('open','AF',expected=False)
    command('scripts/dev/hooks/pre-commit')
    command('scripts/dev/hooks/pre-commit', native=None, expected=False)
    track('snapshot','AF')
    track('snapshot','AF',expected=False)
    command('scripts/dev/hooks/pre-commit', env={**base,'CODEX_THREAD_ID':new}, expected=False)
    publish()
    publish(False, outgoing='0'*40)
    publish(False, prior='a'*40)
    save('holder','claude '+new)
    publish(False)
    save('holder','codex')
    save('active.json',{**record,'holder':'claude'})
    publish(False)
    save('holder','claude '+new)
    command('scripts/dev/hooks/pre-commit',native='claude')
    save('holder','codex')
    save('active.json',record)
    save('AF.closed.json',record)
    transfer = ('transfer','codex','claude','AF')
    track(*transfer,expected=False)
    (state/'active.json').rename(state/'suspended')
    track(*transfer,expected=False)  # remote has no verified checkpoint
    (state/'suspended').rename(state/'active.json')
    publish(False)
    (state/'AF.closed.json').rename(state/'provisional')
    command('git','push','-q','origin','main')
    # An annotated tag may name an earlier commit, only as approved and only once.
    command('git','tag','-a','v1.0.9',past,'-m','Earlier release')
    named = command('git','rev-parse','v1.0.9').strip()
    aside = command('git','commit-tree',head+'^{tree}','-p',head,'-m','Not on main').strip()
    def label(ok, name='v1.0.9', source=named, prior='0'*40):
        command('scripts/dev/hooks/pre-push',expected=ok,data=f'refs/tags/{name} {source} refs/tags/{name} {prior}\n')
    approved = {**record,'scope':record['scope']+['tag'],'tags':{'v1.0.9':past,'aside':aside}}
    save('active.json',{**approved,'scope':record['scope']})
    label(False)
    save('active.json',{**record,'scope':approved['scope']})
    label(False)
    save('active.json',approved)
    label(True)
    label(True, source=past)
    label(False, name='v1.1.0')
    label(False, source=head)
    label(False, prior=past)
    label(False, source='0'*40, prior=named)
    label(False, name='aside', source=aside)
    pair = ''.join(f'refs/tags/{n} {named} refs/tags/{n} {"0"*40}\n' for n in ('v1.0.9','unlisted'))
    command('scripts/dev/hooks/pre-push',expected=False,data=pair)
    save('active.json',record)
    (state/'active.json').rename(state/'suspended')
    for change in (dict(approval='NO'),dict(verified='a'*40),dict(targetThread=old),
                   dict(readiness=''),dict(scope=['verify']),dict(transferTo='codex')):
        save('AF.closed.json',{**record,**change})
        track(*transfer,expected=False)
    save('AF.closed.json',record)
    track('open','AF',expected=False)
    untouched.write_text('changed')
    track(*transfer,expected=False)
    untouched.write_text('keep')
    racers = [sp.Popen(fixture(['python3','-IB','scripts/dev/supervisor.py',*transfer]), cwd=root,
                       stdout=sp.PIPE, stderr=sp.PIPE, env=base) for _ in range(2)]
    assert sorted(p.wait(timeout=15) for p in racers) == [0,1]
    assert 'claude' in track('status')
    save('claude-lead.json',dict(thread=str(uuid.uuid4()),model='opus',effort='high'))
    track('status',expected=False)
    (state/'claude-lead.json').rename(state/'unrelated.json')
    save('holder','codex')
    track(*transfer,expected=False)
    save('holder','claude '+new)
    track(*transfer,expected=False)
    track('transfer','claude','codex','AF', expected=False)
    save('active.json',record)
    publish(False)
    save('holder','conflict')
    track('status',expected=False)
    assert untouched.read_text()=='keep'
    save('holder','claude '+new)
    (state/'claude-thread').chmod(0o644)
    track('status',expected=False)
    (state/'claude-thread').rename(state/'original')
    (state/'claude-thread').symlink_to('original')
    track('status',expected=False)
    assert (state/'original').read_text() == new
print('Handover, rival holders, protected files, approval, hooks and local remote checks passed.')
