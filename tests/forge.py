# @author Florent HAZARD <f.hazard@sowapps.com>
"""Check controller handoff without starting a terminal or contacting the engine."""
import runpy
import subprocess
import tempfile
import uuid
from pathlib import Path
from unittest.mock import patch, Mock

source = Path(__file__).resolve().parents[1]
controller = runpy.run_path(str(source / 'scripts/dev/forge-link.py'))
serve = controller['serve']
with tempfile.TemporaryDirectory() as work:
    private = Path(work)
    until = 1893456000
    values = ('/bin/codex', '/tmp/fixture', '%1', '/tmp/log', str(uuid.uuid4()),
              str(uuid.uuid4()), 'Test session', until)
    offer, driver = Mock(), Mock()
    driver.poll.return_value = driver.returncode = 0
    commands = []
    def launch(args, **kwargs):
        commands.append((args, kwargs))
        return offer if len(commands) == 1 else driver

    with patch.dict(serve.__globals__, PRIVATE=private), patch('signal.signal'), patch('subprocess.Popen', launch):
        with patch.dict(controller['CHECKS'], check_target=Mock(side_effect=ValueError)):
            try:
                serve()
            except ValueError:
                pass
            else:
                raise AssertionError('Invalid target accepted')
            assert not commands
        with patch.dict(controller['CHECKS'], check_target=Mock(), binding=lambda: values):
            assert serve() == 0
    assert len(commands) == 2
    (recipient, options), (link, host) = commands
    assert recipient[:4] == ['docker', 'compose', '--project-name', 'sohub']
    assert options['stdout'] == subprocess.PIPE and host['stdin'] is offer.stdout
    assert 'scripts/offer.php' in recipient and recipient[-1] == link[-1]
    assert recipient[-1] == '2030-01-01T00:00:00Z'
    assert int(subprocess.check_output(['php', '-r', 'echo strtotime($argv[1]);', recipient[-1]])) == until
    assert host['env']['SOHUB_CODEX_BASH_CHILD'] == '1'
    for flag in ('IMAGES', 'STEERING', 'OUTBOUND', 'SHARING'):
        assert host['env']['SOHUB_SESSION_'+flag] == '1'
    print('Local link target, pipe and shared expiry passed.')

    identity = ('same process', 'same transcript')
    monitor = controller['monitor']
    messages = Mock()
    with patch('time.sleep'), patch.dict(controller['CHECKS'], check_target=Mock(
            side_effect=[OSError, subprocess.TimeoutExpired('tmux', 1), identity])):
        monitor(identity, messages)
        controller['CHECKS']['check_target'].assert_called_with(allow_paused=True, renewal=True)
        messages.write.assert_not_called()
    for failure, attempts in [(ValueError, 1), (OSError, 3)]:
        check = Mock(side_effect=failure)
        with patch('time.sleep'), patch.dict(controller['CHECKS'], check_target=check):
            try:
                monitor(identity, messages)
            except failure:
                assert check.call_count == attempts
            else:
                raise AssertionError('Unverifiable pane accepted')
    with patch.dict(controller['CHECKS'], check_target=lambda **kw: ('replaced',)):
        try:
            monitor(identity, messages)
        except ValueError:
            pass
        else:
            raise AssertionError('Changed target accepted')
    descriptors = private / 'descriptors'
    descriptors.mkdir()
    (descriptors/'0').touch()
    (descriptors/'1').touch()
    with patch('os.readlink', side_effect=[FileNotFoundError, '/tmp/rollout-test.jsonl']):
        assert controller['CHECKS']['rollout_files'](descriptors) == {Path('/tmp/rollout-test.jsonl')}
    print('Transient observations, lost target, replacement and descriptor churn passed.')

    route = controller['CHECKS']['route']
    with patch('http.client.HTTPConnection') as local, patch('http.client.HTTPSConnection') as gateway:
        for public, connection in [(False, local), (True, gateway)]:
            response = connection.return_value.getresponse.return_value
            response.status = 302
            response.getheader.return_value = '/login?state=ignored'
            route('app.example.org', '/app/', 302, gateway=public, redirect=('', '', '/login'))
            expected = {} if public else {'Host':'app.example.org', 'X-Forwarded-Proto':'https'}
            connection.return_value.request.assert_called_once_with('GET', '/app/', headers=expected)
            response.getheader.return_value = 'https://other.example.org/login'
            try:
                route('app.example.org', '/app/', 302, gateway=public, redirect=('', '', '/login'))
            except ValueError:
                assert connection.return_value.close.call_count == 2
            else:
                raise AssertionError('Unexpected redirect accepted')
    print('Anonymous routes and redirect boundaries passed.')

    wait = controller['await_expiry']
    with patch.dict(wait.__globals__, active=Mock(return_value=False)), patch('time.sleep'):
        for remaining, current, target, valid in (
                (600, values, identity, False), (0, values, ('different',), False),
                (0, values[:-1] + (until + 1,), identity, False), (0, values, identity, True)):
            with patch('time.time', return_value=until-remaining), patch.dict(
                    controller['CHECKS'], binding=Mock(return_value=current), check_target=Mock(return_value=target)):
                try:
                    wait(values, identity)
                except ValueError:
                    assert not valid
                else:
                    assert valid
    watch = controller['watch']
    settings = private/'link.conf'
    original = '\n'.join(map(str, values))+'\n'
    pair = str(uuid.uuid4()), str(uuid.uuid4())
    settings.write_text(original)
    with patch.dict(watch.__globals__, current_pair=Mock(return_value=pair), eligible=Mock(),
                    await_expiry=Mock(), PRIVATE=private, serve=Mock(return_value=0)), patch.dict(
                    controller['CHECKS'], binding=Mock(return_value=values), check_target=Mock(return_value=identity),
                    SETTINGS=settings), patch('time.time',return_value=until), patch('subprocess.run'):
        eligible = watch.__globals__['eligible']
        with patch.object(eligible,'side_effect',[None, ValueError]):
            try:
                watch()
            except ValueError:
                assert settings.read_text() == original
                watch.__globals__['serve'].assert_not_called()
            else:
                raise AssertionError('Withdrawal ignored')
        eligible.side_effect = None
        assert watch() == 0
        assert settings.read_text() == original.replace(str(until),str(until+86400))
        watch.__globals__['serve'].assert_called_once_with(renewal=pair,expected=identity)
    print('Expiry, early stop, replaced process, changed settings, withdrawal and explicit renewal passed.')

    import json
    matches = controller['CHECKS']['belongs_to_root']
    parent, child = str(uuid.uuid4()), str(uuid.uuid4())
    root = private / ('rollout-test-'+parent+'.jsonl')
    root.touch()
    other = private / ('rollout-test-'+child+'.jsonl')
    spawn = dict(parent_thread_id=parent, depth=1)
    meta = dict(id=child, source=dict(subagent=dict(thread_spawn=spawn)))
    def record():
        other.write_text(json.dumps(dict(type='session_meta', payload=meta))+'\n')
    record()
    assert matches(root, {root, other}) and not matches(root, {other})
    spawn['parent_thread_id'] = str(uuid.uuid4())
    record()
    assert not matches(root, {root, other})
    other.write_text('{"type":"session_meta"}\n')
    assert not matches(root, {root, other})
    print('Only direct delegated transcripts can accompany the pinned root.')

import json
import socket
with tempfile.TemporaryDirectory() as work, socket.socket(socket.AF_UNIX) as publisher:
    ledger = Path(work)
    contact, instance, message, thread = (str(uuid.uuid4()) for _ in range(4))
    publisher.bind(str(ledger/(contact+'.sock')))
    (ledger/'record').write_text(json.dumps(dict(contact=contact,instance=instance,message=message,state='transmitted'))+'\n')
    transcript = ledger/('rollout-'+thread+'.jsonl')
    def event(kind, **fields):
        with transcript.open('a') as out:
            print(json.dumps(dict(type='event_msg', payload=dict(type=kind,turn_id='first',**fields))),file=out)
    event('task_started')
    event('item_completed',thread_id=thread,item=dict(type='UserMessage',
          content=[dict(type='text',text=f": '[SoHub {message}] hello'")]))
    try:
        controller['completed_receipt'](ledger,transcript)
    except ValueError:
        pass
    else:
        raise AssertionError('Unfinished delivery accepted')
    event('task_complete')
    assert controller['completed_receipt'](ledger,transcript)['message']==message
    event('task_started')
    try:
        controller['completed_receipt'](ledger,transcript)
    except ValueError:
        pass
    else:
        raise AssertionError('Newer local task accepted as an idle boundary')
    print('Completed, unfinished and newer local driver handover checks passed.')
