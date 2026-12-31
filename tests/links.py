# @author Florent HAZARD <f.hazard@sowapps.com>
"""Check scoped link profiles with mocks only. No tmux, Docker, network or real client is used."""
import contextlib
import io
import json
import os
import runpy
import socket
import subprocess
import tempfile
import time
import uuid
from pathlib import Path
from unittest.mock import Mock, patch

source = Path(__file__).resolve().parents[1]
links = runpy.run_path(str(source / 'scripts/dev/links.py'))
glob = links['serve'].__globals__
PIN = ('pinned',)
held = []


def mode(path):
    return os.stat(path).st_mode & 0o777


def write(directory, cfg, perm=0o600):
    path = directory / 'config.json'
    path.unlink(missing_ok=True)
    path.write_text(json.dumps(cfg))
    path.chmod(perm)


def fixture(private, name, client='codex', pane='%1'):
    directory = private / 'links' / name
    directory.mkdir(mode=0o700)
    binary = private / client
    if not binary.exists():
        binary.write_text('#!/bin/sh\n')
        binary.chmod(0o755)
    endpoint = socket.socket(socket.AF_UNIX)
    endpoint.bind(str(private / (name + '.s')))
    held.append(endpoint)
    thread = str(uuid.uuid4())
    log = private / (('rollout-2030-' + thread) if client == 'codex' else thread)
    log = log.with_name(log.name + '.jsonl')
    log.write_text('{}\n')
    cfg = dict(client=client, binary=str(binary), socket=str(private / (name + '.s')), pane=pane, log=str(log),
               actor=str(uuid.uuid4()), org=str(uuid.uuid4()), label='Fleet one', until=int(time.time()) + 3600,
               server='forge', project='sohub')
    write(directory, cfg)
    return directory, cfg


def swept(links):
    """Only the abandoned sockets of the ledger go away. A live one, a link and an ordinary file stay."""
    with tempfile.TemporaryDirectory(prefix='sh-') as raw:
        ledger = Path(raw).resolve()
        with socket.socket(socket.AF_UNIX) as dead:
            dead.bind(str(ledger/'dead.sock'))
            dead.listen()
        (ledger/'file.sock').write_text('kept')
        (ledger/'link.sock').symlink_to(ledger/'dead.sock')
        with socket.socket(socket.AF_UNIX) as live:
            live.bind(str(ledger/'live.sock'))
            live.listen()
            links['sweep'](ledger)
            assert sorted(item.name for item in ledger.iterdir()) == ['file.sock', 'link.sock', 'live.sock']


def refused(call, message):
    try:
        call()
    except (ValueError, OSError):
        return
    raise AssertionError(message)


def run_serve(name):
    commands = []
    offer, driver = Mock(), Mock()
    driver.poll.return_value = driver.returncode = 0

    def launch(args, **kwargs):
        commands.append((args, kwargs))
        return offer if len(commands) == 1 else driver
    with patch('signal.signal'), patch('subprocess.Popen', launch), patch.dict(glob, identity=Mock(return_value=PIN)):
        assert links['serve'](name) == 0
    return commands, offer


with tempfile.TemporaryDirectory(dir='/tmp') as raw:
    private = Path(raw).resolve() / 'forge'
    private.mkdir(mode=0o700)
    (private / 'links').mkdir(mode=0o700)
    base = private / 'links'
    patch.dict(glob, PRIVATE=private, BASE=base, MAIN=private / 'link.conf').start()
    # Keep the mock driver away from live recovery slots, including
    # when the host directory exists but the sandbox cannot write there.
    def vault(name):
        folder = private / 'recovery' / name
        folder.mkdir(parents=True, mode=0o700, exist_ok=True)
        return folder

    patch.dict(glob['driver'],vault=vault).start()
    directory, cfg = fixture(private, 'alpha')
    proof = vault('fixture')
    links['remember'](proof,cfg,PIN,False)
    links['remember'](proof,dict(cfg,until=cfg['until']+28800),PIN,True)
    refused(lambda: links['remember'](proof,cfg,('changed',),True),'different process')
    refused(lambda: links['remember'](proof,dict(cfg,actor=str(uuid.uuid4())),PIN,True),'different owner')
    assert links['load']('alpha') == dict(cfg, bash_child=False)
    print('Valid private profile accepted.')

    # Each tampering is refused.
    soon, late = int(time.time()) - 5, int(time.time()) + 90000
    for key, value in [('actor', 'not-a-uuid'), ('org', str(uuid.uuid4()).upper()), ('pane', '1'), ('pane', '%1;ls'),
                       ('client', 'other'), ('binary', 'codex'), ('binary', '/bin/../bin/sh'), ('socket', str(private)),
                       ('log', '/etc/passwd'), ('label', 'bad\nlabel'), ('label', 'x' * 91), ('server', ''),
                       ('project', 'p' * 65), ('until', soon), ('until', late), ('until', True),
                       ('bash_child', 'yes'), ('extra', 'field')]:
        write(directory, dict(cfg, **{key: value}))
        refused(lambda: links['load']('alpha'), key)
    for perm in (0o644, 0o640, 0o400):
        write(directory, cfg, perm)
        refused(lambda: links['load']('alpha'), 'mode %o' % perm)
    write(directory, cfg)
    refused(lambda: links['load']('Alpha'), 'uppercase name')
    refused(lambda: links['load']('../alpha'), 'path name')
    (directory / 'config.json').rename(private / 'real.json')
    (directory / 'config.json').symlink_to(private / 'real.json')
    refused(lambda: links['load']('alpha'), 'symlinked config')
    (directory / 'config.json').unlink()
    (private / 'real.json').rename(directory / 'config.json')
    with patch('os.getuid', return_value=os.getuid() + 1):
        refused(lambda: links['load']('alpha'), 'foreign owner')
    directory.chmod(0o750)
    refused(lambda: links['load']('alpha'), 'shared directory')
    directory.chmod(0o700)
    links['load']('alpha')
    print('Mode, owner, symlink, field and expiry checks passed.')

    def switched(command,env,link,host,messages,observe,recheck,*_,**options):
        assert command[-2]=='--continue-thread'
        refused(recheck,'holder changed on retry')
        refused(observe,'holder changed while awaiting registration')
        # After registration a changed selection must not destroy the live checkpoint.
        checkpoint=options['folder']/'frame'
        checkpoint.write_text('fixture')
        try:
            with patch.dict(glob,exclusive=Mock()):
                recheck()
        finally:
            checkpoint.unlink()
        return 0
    selected=links['load']('alpha')
    with patch('signal.signal'),patch.dict(glob, identity=lambda _:PIN,
            supervise=switched, holder_target=Mock(side_effect=[(selected,PIN),(selected,PIN),None,None])):
        assert links['serve']('alpha',following=True)==0
    with patch.dict(glob,identity=lambda _:PIN,holder_target=lambda *_:None,remember=Mock()) as state:
        refused(lambda:links['serve']('alpha',following=True),'unselected holder before recovery')
        state['remember'].assert_not_called()
    print('Selection checked before recovery and again after any registration wait.')

    claude, claude_cfg = fixture(private, 'beta', 'claude', '%2')
    assert links['load']('beta')['client'] == 'claude'
    write(claude, dict(claude_cfg, bash_child=True))
    assert links['load']('beta')['bash_child'] is True, 'A Claude started from a shell is accepted'
    write(claude, claude_cfg)

    # Command lines, environment and per-client flags.
    os.environ['SECRET_FOR_TEST'] = 'x'
    commands, offer = run_serve('alpha')
    (recipient, options), (link, host) = commands
    assert recipient[:4] == ['docker', 'compose', '--project-name', 'sohub'] and 'scripts/offer.php' in recipient
    assert recipient[-6:-3] == [cfg['actor'], cfg['org'], cfg['label']] and recipient[-3] == link[-1]
    assert recipient[-2] == '--thread' and len(recipient[-1]) == 64 and int(recipient[-1],16)
    assert host['stdin'] is offer.stdout and options['stdout'] == subprocess.PIPE
    assert link[:2] == ['bash', '-ec'] and link[3:11] == [
        'sohub-link', 'codex', cfg['binary'], cfg['socket'], cfg['pane'], cfg['log'], str(directory / 'ledger'), cfg['label']]
    assert not any(call[1].get('shell') for call in commands)
    env = host['env']
    for flag in ('IMAGES', 'STEERING', 'OUTBOUND', 'SHARING', 'ACTIVITY'):
        assert env['SOHUB_SESSION_' + flag] == '1'
    assert env['SOHUB_SESSION_SERVER'] == 'forge' and env['SOHUB_SESSION_PROJECT'] == 'sohub'
    assert 'SOHUB_CODEX_BASH_CHILD' not in env and 'SECRET_FOR_TEST' not in env
    assert mode(directory / 'ledger') == 0o700 and mode(directory / 'link.log') == 0o600
    write(directory, dict(cfg, bash_child=True))
    assert run_serve('alpha')[0][1][1]['env']['SOHUB_CODEX_BASH_CHILD'] == '1'
    write(directory, cfg)
    commands, _ = run_serve('beta')
    assert commands[1][1]['env']['SOHUB_SESSION_STEERING'] == '1' and commands[1][0][4] == 'claude'
    print('Pipe, environment and per-client flags passed.')

    # A replaced client stops both processes.
    offer, driver = Mock(), Mock()
    offer.poll.return_value = driver.poll.return_value = None
    processes = iter([offer, driver])
    with patch('signal.signal'), patch('subprocess.Popen', lambda *a, **k: next(processes)), patch('time.sleep'), \
            patch.dict(glob, identity=Mock(side_effect=[PIN, ('replaced',)])):
        assert links['serve']('alpha') == 1
    driver.send_signal.assert_called_once_with(links['signal'].SIGINT)
    offer.terminate.assert_called_once()
    messages = Mock()
    with patch('time.sleep'), patch.dict(glob, identity=Mock(side_effect=[OSError, subprocess.TimeoutExpired('t', 1), PIN])):
        links['monitor'](cfg, PIN, messages)
    messages.write.assert_called_once_with(b'Local supervisor probe recovered.\n')
    replaced = Mock(side_effect=[('other',), PIN])
    with patch.dict(glob, identity=replaced):
        refused(lambda: links['monitor'](cfg, PIN, messages), 'changed identity')
    replaced.assert_called_once_with(cfg)
    missing = Mock(side_effect=[OSError, OSError, OSError, PIN])
    with patch('time.sleep'), patch.dict(glob, identity=missing):
        try:
            links['monitor'](cfg, PIN, messages)
            raise AssertionError('unbounded target checks')
        except OSError:
            assert missing.call_count == 3
    print('Automatic stop on client replacement passed.')

    # The same pane or conversation cannot be bound twice.
    twin, twin_cfg = fixture(private, 'gamma')
    write(twin, dict(twin_cfg, socket=cfg['socket'], pane=cfg['pane']))
    states = {'alpha': True}
    with patch.dict(glob, active=lambda name: states.get(name, False)):
        refused(lambda: links['exclusive']('gamma', links['load']('gamma')), 'same pane twice')
        write(twin, dict(twin_cfg, log=cfg['log']))
        refused(lambda: links['exclusive']('gamma', links['load']('gamma')), 'same conversation twice')
        states['alpha'] = False
        links['exclusive']('gamma', links['load']('gamma'))
        links['exclusive']('beta', links['load']('beta'))
        # A neighbour written by newer code: a new link stops, a link that recovers goes on. A collision still stops both.
        states['beta'] = True
        neighbour = private/'links/beta'
        known = json.loads((neighbour/'config.json').read_text())
        write(neighbour, dict(known, later_field=True))
        refused(lambda: links['exclusive']('gamma', links['load']('gamma')), 'unreadable neighbour of a new link')
        links['exclusive']('gamma', links['load']('gamma'), recovering=True)
        write(neighbour, dict(known, pane=links['load']('gamma')['pane'], socket=links['load']('gamma')['socket']))
        refused(lambda: links['exclusive']('gamma', links['load']('gamma'), recovering=True), 'collision while recovering')
        write(neighbour, known)
        states['beta'] = False
    print('Duplicate binding prevention passed.')

    # Only per-profile tmux metadata commands are used.
    calls = []

    def record(args, *a, **k):
        calls.append(list(args))
        return Mock(returncode=1)
    def mapped(*parts):
        return private/'run' if parts == ('/run/user',) else Path(*parts)

    with patch('subprocess.run', record), patch.dict(glob, Path=mapped):
        links['stop']('alpha')
        links['listing']()
    assert calls and all(call[0] == 'tmux' for call in calls)
    assert not any(word in call for call in calls for word in ('capture-pane', 'send-keys', 'paste-buffer', 'pipe-pane'))
    assert calls[0][1:3] == ['-S', str(base / 'alpha' / 'ctl.sock')]
    print('Isolated per-profile controller and metadata-only access passed.')

    # State comes from the private log only.
    with patch.dict(glob, active=lambda name: True):
        (directory / 'link.log').write_bytes(b'Waiting for device approval.\n')
        assert links['state']('alpha') == 'waiting for approval'
        (directory / 'link.log').write_bytes(b'Session registered.\n')
        assert links['state']('alpha') == 'registered'
        # The most recent marker wins, whatever its kind.
        (directory / 'link.log').write_bytes(b'Waiting for device approval.\nSession registered.\n')
        assert links['state']('alpha') == 'registered'
        (directory / 'link.log').write_bytes(b'Session registered.\nWaiting for the original pane to resume.\n')
        assert links['state']('alpha') == 'waiting for pane'
        (directory / 'link.log').write_bytes(b'Session registered.\nWaiting for device approval.\n')
        assert links['state']('alpha') == 'waiting for approval'
        (directory / 'link.log').write_bytes(b'nothing yet\n')
        assert links['state']('alpha') == 'starting'
        # A past deadline is reported while the controller is still active, and only then.
        write(directory, dict(cfg, until=int(time.time()) - 5))
        (directory / 'link.log').write_bytes(b'Session registered.\n')
        assert links['state']('alpha') == 'registered; deadline passed, controller still active'
        with patch.dict(glob, active=lambda name: False):
            assert links['state']('alpha') == 'stopped'
        write(directory, dict(cfg, label='bad\nlabel'))
        assert links['state']('alpha') == 'registered'
        write(directory, cfg)
        (directory / 'link.log').chmod(0o644)
        refused(lambda: links['state']('alpha'), 'shared log')
        (directory / 'link.log').chmod(0o600)
    print('Latest marker and expired-but-active reporting passed.')

    # An empty first setup lists zero profiles, while unsafe permissions still fail.
    def listed():
        out = io.StringIO()
        with contextlib.redirect_stdout(out):
            assert links['listing']() == 0
        return out.getvalue()
    with tempfile.TemporaryDirectory(dir='/tmp') as other:
        fresh = Path(other).resolve() / 'forge'
        with patch.dict(glob, PRIVATE=fresh, BASE=fresh / 'links'):
            assert listed() == ''
            fresh.mkdir(mode=0o700)
            assert listed() == ''
            (fresh / 'links').mkdir(mode=0o700)
            assert listed() == ''
            (fresh / 'links').chmod(0o750)
            refused(links['listing'], 'shared links directory')
            (fresh / 'links').chmod(0o700)
            fresh.chmod(0o755)
            refused(links['listing'], 'shared private directory')
            fresh.chmod(0o700)
    with patch.dict(glob, active=lambda name: False):
        assert 'alpha\tstopped\n' in listed()
    print('Empty setup and permission failures passed.')

    # Aliases of a bound conversation are refused, including the dedicated main link.
    with patch.dict(glob, active=lambda name: name == 'alpha'):
        alias = private / ('rollout-2030-' + str(uuid.uuid4()) + '.jsonl')
        os.link(cfg['log'], alias)
        write(twin, dict(twin_cfg, log=str(alias)))
        refused(lambda: links['exclusive']('gamma', links['load']('gamma')), 'hard link to the same transcript')
        alias.unlink()
        (private / 'copy').mkdir(mode=0o700)
        same_thread = private / 'copy' / Path(cfg['log']).name
        same_thread.write_text('{}\n')
        write(twin, dict(twin_cfg, log=str(same_thread)))
        refused(lambda: links['exclusive']('gamma', links['load']('gamma')), 'same thread elsewhere')
    write(twin, twin_cfg)
    main_conf = private / 'link.conf'
    main_conf.write_text('\n'.join(['main', cfg['socket'], cfg['pane'], cfg['log']]) + '\n')
    with patch.dict(glob, active=lambda name: False):
        with patch('subprocess.run', lambda *a, **k: Mock(returncode=0)):
            refused(lambda: links['exclusive']('alpha', links['load']('alpha')), 'main link pane and transcript')
            main_conf.write_text('\n'.join(['main', 'other.sock', '%9', cfg['log']]) + '\n')
            refused(lambda: links['exclusive']('gamma', dict(links['load']('gamma'), log=cfg['log'])), 'main link transcript')
        with patch('subprocess.run', lambda *a, **k: Mock(returncode=1)):
            links['exclusive']('alpha', links['load']('alpha'))
    main_conf.unlink()
    print('Alias and dedicated link binding prevention passed.')
    # Asked again on the phone: only the same conversation, only while its client runs, and never one already open.
    digest = links['thread_key'](links['load']('alpha', expiry=False))
    launched, saved = [], (directory/'config.json').read_bytes()
    write(directory, dict(cfg, until=int(time.time())-60))
    def again(threads, running=lambda _: False, who=lambda _: PIN):
        launched.clear()
        with patch.dict(glob, active=running, identity=who, exclusive=lambda *a, **k: None, launch=lambda name: launched.append(name) or True):
            return links['reopen'](threads)
    assert again({'0'*64}) == [] and not launched, 'Another conversation'
    assert again({digest}, running=lambda _: True) == [] and not launched, 'Already open'
    assert again({digest}, who=Mock(side_effect=ValueError('client gone'))) == [] and not launched, 'Client gone'
    assert json.loads((directory/'config.json').read_text())['until'] < time.time()
    assert again({digest}) == ['alpha'] == launched
    assert time.time()+80000 < links['load']('alpha')['until'] and (directory/'config.json').stat().st_mode & 0o777 == 0o600
    (directory/'config.json').write_bytes(saved)
    # A pairing left by a killed supervisor survives a temporary failure.
    with tempfile.TemporaryDirectory() as memory:
        left = Path(memory)/str(os.getuid())/'sohub-links'/'alpha'
        left.mkdir(parents=True)
        shown = lambda *parts: Path(memory, *parts[1:]) if parts[0] == '/run/user' else Path(*parts)
        with patch.dict(glob, Path=shown, active=lambda _: False, identity=lambda _: PIN,
                        driver={**glob['driver'],'vault':lambda _:left},launch=Mock(side_effect=[True, False])):
            links['remember'](left,links['load']('alpha'),PIN,False)
            assert links['recover']('alpha') is False
            expiry = links['load']('alpha')['until']
            frame=dict(contact=str(uuid.uuid4()),instance=str(uuid.uuid4()),recipient=str(uuid.uuid4()),
                       resume_thread=digest,host='sh_'+'0'*64,session='sh_'+'1'*64,socket=[0,0],
                       deadline=time.strftime('%Y-%m-%dT%H:%M:%SZ',time.gmtime(expiry-28800)))
            glob['driver']['keep'](left,json.dumps(frame).encode()+b'\n')
            assert links['recover']('alpha') is True and (left/'frame').exists()
            assert links['recover']('alpha') is False and (left/'frame').exists()
            assert json.loads((left/'frame').read_bytes())['deadline']==time.strftime('%Y-%m-%dT%H:%M:%SZ',time.gmtime(expiry))
            with patch.dict(glob,recover=Mock(return_value=False)):
                assert not links['reopen']({digest}) and (directory/'config.json').read_bytes()==saved
            # Server committed, output lost. Reuse exactly the same private request.
            write(directory,dict(cfg,until=expiry-28800))
            glob['driver']['keep'](left,json.dumps(frame).encode()+b'\n')
            requests=[]
            def rotate(args,**kw):
                request=json.loads(kw['input'])
                requests.append(request)
                return Mock(returncode=int(len(requests)==1),stdout=(str(request['until'])+'\n').encode())
            with patch.dict(glob,runtime=lambda _:([],{},''),launch=lambda _:True,exclusive=lambda *a,**kw:None,listening=set), patch('subprocess.run',rotate):
                assert not links['recover']('alpha')
                assert links['recover']('alpha')
            assert len(requests)==2 and requests[0]==requests[1] and not (left/'rotation').exists()
            assert json.loads((left/'frame').read_bytes())['host']==requests[0]['new_host']
            (directory/'config.json').write_bytes(saved)
        # A deliberate stop forgets the access before the supervisor ends, so the guard has nothing to bring back.
        (left/'frame').write_text('kept')
        seen = []
        with patch.dict(glob, Path=shown, active=lambda _: True, watching=lambda _: False, relay=Mock(side_effect=ValueError())), \
                patch('subprocess.run', lambda *a, **k: seen.append((left/'frame').exists())):
            assert links['stop']('alpha') == 0 and seen == [False] and not (left/'frame').exists()
    print('Reopening, consistent deadlines, lost response and retry passed.')
    # Prepare a renewal only for the retired original pair and a still-pinned client.
    config = links['load']('alpha')
    pair = (str(uuid.uuid4()),str(uuid.uuid4()))
    eligible = Mock()
    def renew():
        return links['renew']('alpha',config,PIN,pair,eligible)
    with patch('time.time',return_value=config['until']-16), patch('time.sleep') as delay, patch.dict(glob,active=lambda _: False):
        refused(renew,'early retirement')
        assert not delay.called
        check = Mock(side_effect=[OSError(), PIN, ('other',)])
        with patch.dict(glob,active=lambda _: True,identity=check):
            refused(renew,'changed client while waiting')
            assert check.call_count == 3 and delay.call_args.args == (11,)
    refused(lambda: links['serve']('alpha',profile=dict(config,label='other')),'replaced renewal profile')
    with patch('time.time',return_value=config['until']+1), patch('time.sleep'), \
            patch.dict(glob, identity=lambda _: PIN, active=lambda _: False, serve=Mock(return_value=0)), \
            patch('subprocess.run') as start:
        with patch.dict(glob, identity=lambda _: ('different',)):
            refused(renew,'changed client at expiry')
        with patch.dict(glob, active=lambda _: True):
            refused(renew,'old driver still running')
        eligible.side_effect = ValueError('withdrawn')
        refused(renew,'revoked binding')
        assert not start.called
        eligible.side_effect = None
        old = os.umask(0o077)
        try:
            assert renew()==0
        finally:
            os.umask(old)
        eligible.assert_called_with([config[k] for k in ('actor','org','label','until')],pair,closed=True)
        glob['serve'].assert_called_once_with('alpha',renewal=pair,expected=PIN,profile=links['load']('alpha'))
        assert links['load']('alpha')==dict(config,until=config['until']+1+86400)
    print('Original device renewal, new approval, withdrawal and changed target passed.')
    for endpoint in held:
        endpoint.close()
    print('Scoped link profile checks passed.')

# A queue handover never guesses the missing part of an abbreviated line.
queued = runpy.run_path(str(source / 'scripts/dev/queued.py'))
message = str(uuid.uuid4())
line = f""": '[SoHub {message}] "Hello"'"""
visible = ['Working (esc to interrupt)', '• Queued follow-up inputs', '  ↳ '+line,
           '    shift+← edit last queued message', '', '› Ask Codex to do anything', '']
read = lambda rows: queued['queue_line']('\n'.join(rows),len(rows)-2)
assert read(visible) == (message,line)
refused(lambda: read(visible[:2]+[visible[2]]+visible[2:]),'another queued item')
refused(lambda: read(visible[:-2]+['› local text','']),'draft')
refused(lambda: read(visible[:2]+['  ↳ '+line[:-1]+'…']+visible[3:]),'abbreviated item')
print('Exact native queue, ambiguity, draft and truncation checks passed.')

# A complete start and user receipt can be many windows behind the queue.
with tempfile.TemporaryDirectory() as work:
    thread, root = str(uuid.uuid4()), str(uuid.uuid4())
    path = Path(work)/('rollout-'+thread+'.jsonl')
    def event(kind, **fields):
        return json.dumps(dict(type='event_msg',payload=dict(type=kind,turn_id=root,
            thread_id=thread,root_turn_id=root,**fields)))+'\n'
    with path.open('w') as stream:
        stream.write(event('task_started',started_at=1,turn_attribution={'turn_trigger':'user'}))
        stream.write(event('item_completed',item={'type':'UserMessage'}))
        for _ in range(35):
            stream.write('{"type":"response_item","text":"'+'a'*1048576+'"}\n')
    assert queued['boundary'](path)[1:]==(root,path.stat().st_size)
    with path.open('rb') as stream:
        refused(lambda:queued['last_lifecycle'](stream,path.stat().st_size,reach=8000000),'missing start')
    with path.open('a') as stream:
        stream.write(event('turn_aborted'))
    refused(lambda:queued['boundary'](path),'aborted local turn')
print('Long queue boundary, missing start and abort passed.')

# A relay older than any file it loads is reported. Documentation and web changes are not relay code.
with tempfile.TemporaryDirectory() as work:
    root = Path(work)
    for folder in ('scripts','src/Link','src/Protocol','web'):
        (root/folder).mkdir(parents=True)
    for name in ('scripts/link.php','src/Link/A.php','src/Protocol/B.php','web/app.js'):
        (root/name).write_text('x')
        os.utime(root/name,(1000,1000))
    assert not links['outdated'](1001,root)
    os.utime(root/'web/app.js',(2000,2000))
    assert not links['outdated'](1001,root)
    os.utime(root/'src/Protocol/B.php',(2000,2000))
    assert links['outdated'](1001,root) and not links['outdated'](2001,root)
refused(lambda: links['relay']('missing-profile'),'unknown profile')
print('Outdated relay and unknown profile passed.')

# A submission can outlast the short delay. Its ledger says so until the outcome is known.
with tempfile.TemporaryDirectory() as work:
    ledger = Path(work)/'entry'
    receipt = Path(work)/('a'*64+'.plan')
    receipt.touch()
    ledger.touch()
    assert not links['typing'](receipt) and links['typing'](ledger)
    receipt.write_text('broken')
    assert links['typing'](receipt)
    for state, age, busy in (('unknown',30,True),('transmitted',30,False),('transmitted',1,True),('unknown',600,False)):
        ledger.write_text(json.dumps(dict(state='deferred'))+'\n'+json.dumps(dict(state=state))+'\n')
        os.utime(ledger,(time.time()-age,)*2)
        assert links['typing'](ledger) is busy, (state,age)
print('Relay reload waits for a submission in progress.')

swept(links)
print('Socket of a dead relay swept, others kept.')

# A launcher may replace its process and pane, but never the thread, log or server.
def resume_cases(client):
    thread = str(uuid.uuid4())
    name = 'rollout-t-'+thread if client=='codex' else thread
    cfg = dict(client=client,binary='/clients/'+client,log='/logs/'+name+'.jsonl')
    old = ['server','session','%1','100','born','999999999','born',1,2,3,4]
    new = ('server','session','%4','101','now','101','now',1,2,3,4)
    command = b'resume' if client=='codex' else b'--resume'
    accepted = b'\0'.join([client.encode(),command,thread.encode(),b''])
    def find(rows, cmd=accepted, pin=new, transcript=True, endpoint=None):
        probe = dict(belongs_to_root=lambda *args:transcript,rollout_files=lambda folder:[])
        with patch.dict(glob, identity=lambda item:pin,proc=lambda pid:(pid,'(client)')), \
             patch('shutil.which',return_value=None), patch('runpy.run_path',return_value=probe), \
             patch.object(Path,'resolve',return_value=Path(cfg['binary'])),patch.object(Path,'read_bytes',return_value=cmd):
            return links['resumed_client'](cfg,old,rows,endpoint)
    rows=['%4|101|0|0']
    chosen, target = find(rows)
    assert target==new and chosen['pane']=='%4' and cfg.get('pane') is None
    refused(lambda:find(rows+rows),'ambiguous resume')
    refused(lambda:find(['%4|101|0|1']),'synchronized panes')
    refused(lambda:find(rows,b'resume\0different\0'),'another conversation')
    refused(lambda:find(rows,pin=new[:-1]+(9,)),'different transcript inode')
    refused(lambda:find(rows,pin=('other',)+new[1:]),'different server')
    assert find(rows,pin=('other',)+new[1:],endpoint=('/managed','%4','101'))[0]['socket']=='/managed'
    refused(lambda:find(rows,endpoint=('/managed','%4','202')),'different managed process')
    if client=='codex':
        refused(lambda:find(rows,transcript=False),'another foreground file')
    else:
        refused(lambda:find(rows,accepted+b'--fork-session\0'),'fork is another thread')
    old[5]=str(os.getpid())
    refused(lambda:find(rows),'old process alive')


for client in ('claude','codex'):
    resume_cases(client)
print('Explicit same-thread resumes verified on both clients. Ambiguous and unrelated clients refused.')


def managed_holder(client):
    with tempfile.TemporaryDirectory() as raw:
        root=Path(raw).resolve()/'project'
        private=root/'local/forge'
        private.mkdir(mode=0o700,parents=True)
        (private/'links').mkdir(mode=0o700)
        profile,cfg=fixture(private,'holder',client)
        home=root/'local/supervisor'
        home.mkdir(mode=0o700)
        thread=Path(cfg['log']).stem[-36:]
        def put(path,value):
            path.write_text(value)
            path.chmod(0o600)
        put(profile/'launcher.json',json.dumps(dict(root=str(root),code='ADP')))
        put(home/'thread',thread)
        put(home/'claude-lead.json',json.dumps(dict(thread=thread)))
        put(home/'holder',client+' '+thread)
        old=Path(cfg['log']).stat()
        endpoint=(cfg['socket'],'%2','222')
        proposed=dict(cfg,pane='%2',bash_child=False)
        match=Mock(return_value=(proposed,PIN))
        with patch.dict(glob,ROOT=root,PRIVATE=private,BASE=private/'links',locate=lambda *_:endpoint,
                        resumed_client=match,exclusive=Mock(),listening=lambda:set()), \
                patch.dict(glob['driver'],vault=lambda _:home),patch('subprocess.check_output',return_value='%2|222|0|0'):
            links['enable_holder']('holder')
            (profile/'follow.json').chmod(0o600)
            current=links['load']('holder')
            assert links['holder_target']('holder',current)==(proposed,PIN)
            assert match.call_args.kwargs['bound_log']==(old.st_dev,old.st_ino)
            put(home/'holder','other '+thread)
            assert links['holder_target']('holder',current) is None
            refused(lambda:links['prepare_holder']('holder'),'wrong lead')
            put(home/'holder',client+' '+thread)
            refused(lambda:links['holder_target']('holder',dict(current,actor=str(uuid.uuid4()))),'wrong owner')
            put(home/'frame','in flight')
            refused(lambda:links['prepare_holder']('holder'),'in-flight continuation')
            (home/'frame').unlink()
            match.side_effect=[(proposed,PIN),None]
            refused(lambda:links['prepare_holder']('holder'),'holder changed during selection')
            assert links['load']('holder')==current
            match.side_effect=None
            oldmask=os.umask(0o077)
            try:
                links['prepare_holder']('holder')
            finally:
                os.umask(oldmask)
            assert links['load']('holder')['pane']=='%2'


for client in ('claude','codex'):
    managed_holder(client)
print('Managed lead handover selects only the configured owner, client and transcript.')

# A delivery observer upgrade must preserve its managed supervisor's pairing.
# Test the maintenance decision using mocks, never actual processes or signals.
refresh = runpy.run_path(str(source/'scripts/dev/reload-supervisor.py'))
before = dict(ready_for_reload=True,health='healthy',submissions='idle',
              pairing=dict(recovery_frame=True),supervisor=dict(inherited=True,outdated=True))
assert refresh['eligible'](before)
for branch in (dict(ready_for_reload=False),dict(health='degraded'),dict(submissions='recent'),
               dict(pairing=dict(recovery_frame=False)),dict(supervisor=dict(inherited=False,outdated=True)),
               dict(supervisor=dict(inherited=True,outdated=False))):
    assert not refresh['eligible']({**before,**branch})
endpoint = Mock()
endpoint.stat.return_value.st_ctime_ns = 11
snap = (101,102,PIN,dict(until=999),endpoint,10)
for changed in (True,False):
    verify = Mock(side_effect=[snap, (103,*snap[1:]) if changed else snap])
    approved = dict(health='healthy',supervisor=dict(outdated=False),relay=dict(outdated=False))
    with patch.dict(refresh['replace'].__globals__,snapshot=verify,
                    CHECK=dict(inspect=Mock(return_value=approved)),
                    LINK=dict(state=Mock(return_value='registered'),resume=Mock(return_value=0),
                              load=Mock(return_value=snap[3]),relay=Mock(return_value=104))), \
         patch('os.pidfd_open',return_value=200), patch('os.close'), \
         patch('signal.pidfd_send_signal') as send, patch('time.sleep'):
        try:
            refresh['replace']('sample')
        except ValueError:
            assert changed
            send.assert_not_called()
        else:
            assert not changed
            send.assert_called_once_with(200, refresh['signal'].SIGTERM)
print('Only the unchanged, idle, recoverable supervisor may be replaced.')
