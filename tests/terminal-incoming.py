# @author Florent HAZARD <f.hazard@sowapps.com>
"""The fixture drives MCP on behalf of the local test model. Only its client ancestry is substituted."""
from contextlib import redirect_stdout
from base64 import b64decode
from io import StringIO
import json
import os
from pathlib import Path
import runpy
import sys
from threading import Event
import time
import uuid
from unittest.mock import patch


def launch(client, root, args):
    # Disposable client settings and a private ledger. Exercise only these fixture calls.
    bridge = ['-IB', str(Path('scripts/dev/sohub-mcp.py').resolve())]
    env = dict(SOHUB_REMOTE_LEDGER=str(root/'ledger'))
    tools = ['sohub_route', 'sohub_message', 'sohub_photo', 'sohub_captures', 'sohub_status']
    if client == 'claude':
        config = dict(type='stdio', command=sys.executable, args=bridge, env=env)
        args += ['--mcp-config', json.dumps({'mcpServers': {'sohub-session':config}}),
                 '--allowedTools', *['mcp__sohub-session__'+name for name in tools]]
    else:
        for key, value in dict(command=sys.executable, args=bridge, enabled_tools=tools,
                               default_tools_approval_mode='approve', **{'env.SOHUB_REMOTE_LEDGER':env['SOHUB_REMOTE_LEDGER']}).items():
            args += ['-c', 'mcp_servers.sohub_session.'+key+'='+json.dumps(value)]


def exercise(client, root, server, adapter, check):
    agent = runpy.run_path('scripts/dev/agent.py')['main']
    bridge = runpy.run_path('scripts/dev/sohub-mcp.py')['call']

    def run(argv, body):
        assert not body
        out = StringIO()
        try:
            with redirect_stdout(out):
                return agent(argv), out.getvalue()
        except (ValueError, OSError):
            return 1, out.getvalue()

    def command(name):
        print('incoming-'+name, file=adapter.stdin, flush=True)

    def read(**changes):
        return bridge('sohub_message', dict(args, **changes))

    def receipts():
        command('receipts')
        return json.loads(adapter.stdout.readline()) or {}

    for kind in ('interrupted', 'single', 'group', 'answer'):
        server.release.clear()
        server.accepted.clear()
        command(kind)
        contact, (pid, start), message_id, *references = json.loads(adapter.stdout.readline())
        assert server.accepted.wait(5) and server.references[-1] == message_id
        args = dict(contact=contact, message_id=message_id)
        binding = (root/'ledger', contact, client, (1, 2, 3, 4, False, pid, start))
        with patch.dict(bridge.__globals__, run=run), patch.dict(agent.__globals__, MCP=True, resolve=lambda: binding):
            proof = lambda: bridge('sohub_status',dict(permission_for=contact))
            assert read(path='/tmp')['isError'] and read(message_id='invalid')['isError']
            assert read(page=True)['isError'] and read(page=0)['isError']
            assert read(contact=str(uuid.uuid4()))['isError']
            if kind == 'interrupted':
                assert read()['isError']
                assert proof()['isError']
            mask = os.umask(0o077)
            try:
                assert not bridge('sohub_route', dict(contact=contact))['isError']
            finally:
                os.umask(mask)
            command('revoked')
            assert read()['isError']
            assert proof()['isError']
            # A complete inline answer does not need a tool read to prove receipt.
            status = 'started' if kind == 'answer' else 'absent'
            check('incoming-status', status)
            if kind != 'answer':
                assert receipts() == dict(referenced_message=message_id)
                assert not receipts()
            command('listen')
            assert bridge('sohub_status',dict(permission_for=str(uuid.uuid4())))['isError']
            if kind in ('interrupted','single'):
                evidence = json.loads(proof()['content'][0]['text'])['permission']
                instant = evidence.pop('at_ms')
                assert 0 < instant <= time.time()*1000
                assert evidence==dict(choice=2,key=2,signal='tmux_accepted',observation='unconfirmed',report='report_lost')
                responses = iter([binding,binding,None])
                with patch.dict(agent.__globals__,resolve=lambda:next(responses)):
                    rejected = proof()
                    assert rejected['isError'] and 'tmux_accepted' not in str(rejected)
            if kind == 'single':
                # The replacement has no pending entry or page cursor for the earlier turn.
                assert read(message_id=interrupted, page=2)['isError']
                for page, marker in enumerate('wxyz', 1):
                    restored = read(message_id=interrupted, page=page)
                    assert not restored['isError']
                    body = json.loads(restored['content'][0]['text'])
                    assert body == dict(id=interrupted, page=page, pages=4,
                                        messages=[dict(id=interrupted, text=marker*4096, images=[])])
                    if page == 1:
                        # Neither the newer message nor a skipped page completes this one.
                        assert read(page=2)['isError']
                        assert read(message_id=interrupted, page=3)['isError']
                        assert not receipts()
                        command('listen')
                assert receipts() == dict(retrieved_message=interrupted)
                assert not receipts()
                check('incoming-status', 'absent')
                command('listen')
            assert read(message_id=str(uuid.uuid4()))['isError']
            # A different process before the reply must never see the returned text or acknowledge it.
            responses = iter([binding, binding, None])
            with patch.dict(agent.__globals__, resolve=lambda: next(responses)):
                denied = read()
                assert denied['isError'] and '/private' not in str(denied) and 'xxxxx' not in str(denied) and 'wwwww' not in str(denied)
            check('incoming-status', status)
            command('listen')
            assert read(page=2)['isError']
            if kind == 'answer':
                # The next GET would succeed. A transport failure must not trigger a legacy retry.
                command('outage')
                assert read()['isError']
                assert receipts() == dict(started_message=message_id)
                command('listen')
            if kind == 'single':
                simulate = dict(contact=contact, kind='code', bytes=42)
                assert read(page=4)['isError']
                command('foreign')
                command('listen')
                assert bridge('sohub_reception', simulate)['isError'] and read()['isError']
                command('refuse')
                command('listen')
                assert read()['isError']
                command('file')
                command('listen')
                decision = json.loads(bridge('sohub_reception', simulate)['content'][0]['text'])
                assert decision['key'] == 'text' and decision['mode'] == 'file'
                for page in range(1, 5):
                    fragment, = json.loads(read(page=page)['content'][0]['text'])['messages']
                    assert 'text' not in fragment and Path(fragment['file']['path']).read_bytes() == b'x'*4096
                assert not receipts()
                check('incoming-status', 'absent')
                command('auto')
                command('listen')
            result = read()
            assert not result['isError'], result
            answer = json.loads(result['content'][0]['text'])
            rows = answer['messages']
            assert answer['id'] == rows[0]['id'] == message_id and '/tmp/' not in str(answer)
            if kind == 'interrupted':
                interrupted = message_id
                assert rows[0]['text'] == 'w'*4096
                assert not receipts()
                server.release.set()
                time.sleep(1.2)
                check('answer', 'sent')
                check('ready', 'yes')
                continue
            if kind == 'answer':
                question, = references
                assert rows[0]['reply_context'] == dict(id=question, excerpt='Pick a priority')
                assert result['structuredContent'] == dict(id=message_id, in_reply_to=question,
                                                            answers=[dict(id='priority', values=['High'])])
                assert answer['pages'] == 1 and rows[0]['text'] == 'Priority: "High"'
                assert read(message_id=question)['isError']
            elif kind == 'single':
                assert answer['pages'] == 4 and rows == [dict(id=message_id, text='x'*4096, images=[])]
                for page in range(2, 5):
                    check('incoming-status', 'absent')
                    command('listen')
                    assert json.loads(read(page=page)['content'][0]['text']) == dict(answer, page=page)
            else:
                assert answer['pages'] == 3 and [row['text'] for row in rows] == ['/private\n'+'é\t'*1362+'!']
                second, = json.loads(read(page=2)['content'][0]['text'])['messages']
                assert second['text'] == 'b'*4095 and second['id'] != message_id
                assert second['reply_context']['excerpt'] == 'Earlier question'
                assert read(message_id=second['id'])['isError']
                tail = json.loads(read(page=3)['content'][0]['text'])['messages']
                assert tail[0]['id'] == second['id']
                assert tail[0]['reply_context'] == second['reply_context']
                assert tail[0]['documents'] == second['documents']
                document, = second['documents']
                assert document['name'] == 'Étude.js' and document['size'] == 8
                args_file = dict(contact=contact, reply=second['id'], file_id=document['id'])
                assert bridge('sohub_file',dict(args_file,reply=message_id))['isError']
                document_result = bridge('sohub_file',args_file)
                assert not document_result['isError'], document_result
                receipt = json.loads(document_result['content'][0]['text'])
                assert all(receipt[key] == value for key, value in document.items())
                assert Path(receipt['path']).read_bytes() == b'data\0raw'
                assert [row['text'] for row in tail] == ['🔔', 'Part 3', 'Part 4', 'Part 5']
                assert [len(row['images']) for row in tail] == [0, 1, 0, 0]
                photo = dict(contact=contact, reply=message_id, image_id=tail[1]['images'][0])
                for key in photo:
                    assert bridge('sohub_photo', dict(photo, **{key:str(uuid.uuid4())}))['isError']
                assert bridge('sohub_photo', dict(photo, path='/tmp'))['isError']
                block, = bridge('sohub_photo', photo)['content']
                assert block['type'] == 'image' and block['mimeType'] == 'image/png'
                assert b64decode(block['data'], validate=True) == Path('web/icon-192.png').read_bytes()
                assert set(block) == {'type', 'mimeType', 'data'}
                command('inline')
                command('listen')
                assert bridge('sohub_photo', photo)['content'] == [block]
                command('file')
                command('listen')
                descriptor = json.loads(bridge('sohub_photo', photo)['content'][0]['text'])
                assert Path(descriptor['path']).read_bytes() == Path('web/icon-192.png').read_bytes()
                command('refuse')
                command('listen')
                assert bridge('sohub_photo', photo)['isError']
                command('auto')
                command('revoked')
                assert bridge('sohub_photo', photo)['isError']
                assert bridge('sohub_file',args_file)['isError']
                check('incoming-status', 'started')
                command('listen')
            assert read() == result
            check('incoming-status', 'started')
            assert receipts() == dict(started_message=message_id, retrieved_message=message_id)
            server.release.set()
            time.sleep(1.2)
            check('answer', 'sent')
            check('ready', 'yes')
            command('listen')
            assert read() == result
            if kind == 'group':
                assert bridge('sohub_photo', photo)['content'] == [block]
            check('incoming-status', 'absent')
    print(client, 'interrupted and late reads, ordered quotes, photos, revoked access, pin loss and checkpoint passed')

    # One complete call from the real foreground process through the native stdio server and private socket.
    server.release.clear()
    server.accepted.clear()
    command('native')
    contact, _, message_id, *images = json.loads(adapter.stdout.readline())
    assert len(images) == 4
    image_id = images[-1]
    assert server.accepted.wait(5)
    calls = [('sohub_route', dict(contact=contact))] + [
        ('sohub_message', dict(contact=contact, message_id=message_id, page=i)) for i in range(1,5)]
    calls.append(('sohub_photo', dict(contact=contact, reply=message_id, image_id=image_id)))
    screen_id='909ab3a4-20a0-4b56-a583-7783e8842048'
    calls.append(('sohub_captures', dict(contact=contact)))
    calls.append(('sohub_captures', dict(contact=contact, image_id=screen_id)))
    calls.append(('sohub_status', dict(permission_for=contact)))
    seen = Event()
    received = []

    def mobile_call(chat):
        if len(calls) < 8:
            outputs = [record for record in chat if record.get('type') == 'function_call_output']
            if client == 'claude':
                outputs = [item for record in chat if isinstance(record.get('content'), list)
                           for item in record['content'] if item.get('type') == 'tool_result']
            received.append(json.dumps(outputs[-1] if outputs else {}))
        if calls:
            return calls.pop(0)
        seen.set()
        server.mobile_call = None

    server.mobile_call = mobile_call
    command('listen')
    # Even a correct tuple on a foreign socket must fail the native process check.
    with patch.dict(bridge.__globals__, run=run), patch.dict(agent.__globals__, MCP=True, resolve=lambda: binding):
        assert read(message_id=message_id)['isError']
        assert bridge('sohub_status',dict(permission_for=contact))['isError']
    check('incoming-status', 'absent')
    command('listen')
    server.release.set()
    assert seen.wait(18), 'No native tool result'
    assert len(received) == 8
    for i, response in enumerate(received[:4], 1):
        assert message_id in response and 'wxyz'[i-1]*4096 in response and f'sohub_message_{i}' in response, response[-240:]
    assert 'sohub_photo_0' in received[4] and 'image' in received[4] and 'iVBORw0KGgo' in received[4], received[4][:160]
    # Clients may append a local cache annotation. No relay transfer path can be in the MCP result.
    assert 'folder'*32 not in received[4] and 'Photo unavailable' not in received[4]
    assert screen_id in received[5] and 'iVBORw0KGgo' in received[6], [r[:120] for r in received[5:]]
    assert 'tmux_accepted' in received[7] and 'report_lost' in received[7], received[7][:240]
    assert 'instance_hash' not in received[7] and 'thread_key' not in received[7]
    check('incoming-status', 'started')
    time.sleep(1.2)
    check('answer', 'sent')
    assert not list((root/('folder'*32)).glob('sohub-*'))
    print(client, 'native MCP route, caller, complete result and correlated reply passed')
