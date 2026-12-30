# @author Florent HAZARD <f.hazard@sowapps.com>
"""Validate the custom channel boundary and exercise the real hub in the offers suite."""
import http.client
import base64
import hashlib
import io
import json
from pathlib import Path
import runpy
import sys
import tempfile
import threading
import time
import uuid
from unittest.mock import Mock, patch

REMOTE = Path(__file__).resolve().parents[1]/'scripts/remote'
sys.path.insert(0, str(REMOTE))
from workstation import Gateway, Workstation, Standby, prepare, keys, HUB, MCP, INTAKE, public_read
from exchange import ReadPermissions, check, stamp
plugin = runpy.run_path(str(REMOTE/'claude-channel.py'))
Channel = plugin['Channel']


class Fixture:
    truncate = retry = None

    def __init__(self, host, timeout):
        check(host in (HUB, MCP) and timeout < 10)
        self.host = host

    def request(self, method, path, body, headers):
        check(headers['Authorization'] == 'Basic dGVzdDprZXk=')
        if path == INTAKE:
            check(self.host == HUB and method == 'POST' and 'X-SoHub-Authorization' not in headers)
        else:
            check(headers['X-SoHub-Authorization'].startswith('Bearer sh_'))
        if Fixture.retry:
            check(Fixture.retry == (path, body))
            Fixture.retry = None
        print(json.dumps([self.host, method, path, body.decode() if body is not None else None, headers]), flush=True)
        self.status, data, self.binary = json.loads(input())
        self.data = base64.b64decode(data) if self.binary else data.encode()
        self.length = str(len(self.data))
        if path == Fixture.truncate:
            Fixture.truncate = None
            Fixture.retry = (path, body)
            self.data = self.data[:-1]

    def getresponse(self):
        return self

    def read(self, length):
        return self.data[:length]

    def getheader(self, name, default=None):
        if name == 'Content-Length':
            return self.length
        if name == 'Content-Type':
            return 'application/octet-stream' if self.binary else 'application/json'
        return default

    def close(self):
        pass


def fixture(root):
    secrets = json.loads(input())
    for name, value in [('forge','Basic dGVzdDprZXk=\n'), ('keys.json', json.dumps(secrets))]:
        file = root/name
        file.write_text(value)
        file.chmod(0o600)
    gateway = Gateway(root, Fixture)
    review = gateway.request_enrollment()
    check(review == gateway.request_enrollment())
    link = Workstation(root, gateway)
    events = []
    check(not link.step(lambda event: events.append(event) is None) and not events)
    print(json.dumps(['opened']), flush=True)
    message = json.loads(input())
    # Force both processes to report in the same server observation second.
    sample = time.time()
    Fixture.truncate = '/api/v1/deliveries.ack.v1'
    with patch('workstation.time.time', return_value=sample):
        try:
            link.step(lambda event: events.append(event) is None)
            raise AssertionError('Expected an interrupted acknowledgement')
        except http.client.IncompleteRead:
            pass
    check([event['id'] for event in events] == [message])
    check(events[0]['paired_author'] == 'Mobile' and len(events[0]['images']) == 1)
    answer = dict(reply=message, message='Linked answer')
    receipt = link.publish('reply', answer)
    check(Fixture.retry is None)
    check(link.photo(message, events[0]['images'][0]) == ('image/png', (REMOTE.parents[1]/'web/icon-192.png').read_bytes()))
    link.close()
    link = Workstation(root, gateway, permissions=ReadPermissions('/docs/README.md', lambda: True))
    with patch('workstation.time.time', return_value=sample):
        check(not link.step(lambda event: events.append(event) is None) and len(events)==1)
    check(link.publish('reply', answer) == receipt)
    declared = link.publish('declare', dict(reply=message, request=str(uuid.uuid4()),
        expires_at=stamp(int(time.time())+120), key='report', version=1, title='Prepare report',
        description='Read the current observations', cancellable=True))
    check(json.loads(declared)['key'] == 'report')
    Fixture.truncate = '/mcp'
    link.publish('question', dict(reply=message, message='Choose a color', form=[
        dict(id='color', kind='single', required=True, label='Color', options=['Red','Blue'])]))
    check(Fixture.retry is None and Fixture.truncate is None)
    plan = link.publish('plan', dict(reply=message, message='One action', plan=dict(
        key='Integration', version=1, title='Integration', duration='5 min', progress='0 to 100%',
        lots=[dict(name='Check', result='Verify', duration='5 min')])))
    plan_id = plan.removeprefix('Recorded reply ').removesuffix('.')
    withdraw = dict(message_id=plan_id, resolution='closed')
    check(json.loads(link.publish('resolve', withdraw)) == dict(id=plan_id, resolution='closed'))
    try:
        link.publish('resolve', dict(withdraw, resolution='handled'))
        raise AssertionError('Changed the decision on a withdrawn request')
    except ValueError:
        pass
    # While the workstation sleeps the simulated phone answers and both access contexts expire.
    print(json.dumps(['answer']), flush=True)
    question, selection = json.loads(input())
    link.refresh_at = 0
    check(link.step(lambda event: events.append(event) is None))
    check([event['id'] for event in events] == [message, selection])
    check(events[-1]['quoted_message'] == question and events[-1]['answers'] == [dict(id='color',values=['Blue'])])
    check(events[-1]['text'].startswith('Color: "Blue"'))
    link.publish('reply', dict(reply=selection, message='Selection received'))
    check(not link.step(lambda event: events.append(event) is None) and len(events) == 2)
    # Read again after restart and after a later turn. No receipt or dispatch is replayed.
    channel = Channel(io.BytesIO(), link)
    channel.ready.set()
    def historical(mid):
        answer = channel.call('sohub_message', dict(message_id=mid))
        check(not answer['isError'])
        record = json.loads(answer['content'][0]['text'])
        check(record['id'] == mid and record['historical'] is True)
        return record
    recovered = historical(selection)
    check(recovered['in_reply_to'] == question and recovered['answers'] == events[-1]['answers'])
    check(historical(message)['images'] == events[0]['images'])
    picture = channel.call('sohub_photo', dict(reply=message, image_id=events[0]['images'][0]))
    check(base64.b64decode(picture['content'][0]['data'], validate=True) == (REMOTE.parents[1]/'web/icon-192.png').read_bytes())
    check(channel.call('sohub_post', dict(reply=selection, message='Replay'))['isError'])
    check(not channel.seen and not channel.sink.getvalue())
    check(json.loads(link.publish('peers', {}))['items'] == [])
    print(json.dumps(['grant']), flush=True)
    dialogue, peer, notice = json.loads(input())
    link.exchange.peer_after = 0
    check(link.step(lambda event: events.append(event) is None))
    check(events[-1]['kind'] == 'peer' and events[-1]['id'] == notice and 'text' not in events[-1])
    # The server's clock has advanced past expiry while the local timer still looks current.
    print(json.dumps(['sleep']), flush=True)
    check(json.loads(input()) and link.refresh_at > time.time())
    listing = json.loads(link.publish('peers', {}))
    check(listing == dict(contact=link.contact, items=[dict(id=dialogue, peer_id=peer, name='Channel peer')],
                          messages=[]))
    check(not link.step(lambda event: events.append(event) is None) and len(events) == 3)
    print(json.dumps(['awake']), flush=True)
    check(json.loads(input()))
    query = dict(dialogue_id=dialogue)
    exact = dict(query, message_id=notice)
    entry, = json.loads(link.publish('peers', exact))['messages']
    check(entry['id'] == notice and entry['source_id'] == peer and entry['text'] == 'Peer data only')
    page = json.loads(link.publish('peers', query))
    check(entry['text_bytes'] == len(entry['text'].encode()) and page['messages'] == [entry] and not page['has_more'])
    private = dict(query, in_reply_to=notice, text='Private answer')
    check(link.publish('peer-send', private) == link.publish('peer-send', private))
    print(json.dumps(['withdraw']), flush=True)
    check(json.loads(input()) and not json.loads(link.publish('peers', {}))['items'])
    for kind, args in [('peers', query), ('peers', exact), ('peer-send', private)]:
        try:
            link.publish(kind, args)
            raise AssertionError('Accepted a revoked grant')
        except ValueError:
            pass
    verdicts = []
    link.permission(dict(request_id='abcde', tool_name='Read', description='Read file',
                         input_preview='{"file_path":"/docs/README.md"}'),
                    lambda key, behavior, until: verdicts.append((key, behavior)) is None)
    print(json.dumps(['permission']), flush=True)
    check(json.loads(input()) and link.step(lambda event: events.append(event) is None))
    check(verdicts == [('abcde', 'deny')] and len(events) == 3)
    for phrase in ('Linked answer', 'Choose a color', 'Blue', 'Selection received', 'Private answer', 'Peer data only'):
        check(phrase not in (root/'receipts.json').read_text())
    link.close()


def resolution(root):
    gateway = Mock()
    gateway.refresh.return_value = dict(contact=str(uuid.uuid4()), instance=str(uuid.uuid4()),
                                        recipient=str(uuid.uuid4()), until=int(time.time())+86400)
    link = Workstation(root, gateway)
    channel = Channel(io.BytesIO(), link)
    original = str(uuid.uuid4())
    args = dict(message_id=original, resolution='handled')
    receipt = dict(id=original, resolution='handled')
    try:
        check(channel.call('sohub_resolve', args)['isError'])
        channel.ready.set()
        check(channel.call('sohub_resolve', dict(args, resolution='GO'))['isError'])
        check(not gateway.call.called)
        def respond(operation, request):
            check(operation == 'agents.resolve.v1' and request['input'] == args)
            return dict(request_id=request['request_id'], result=receipt)
        gateway.call.side_effect = respond
        answer = channel.call('sohub_resolve', args)
        check(not answer['isError'] and json.loads(answer['content'][0]['text']) == receipt)
        intent = gateway.call.call_args.args[1]
        gateway.call.side_effect = None
        for invalid in [dict(receipt, id=str(uuid.uuid4())), dict(receipt, resolution='closed'),
                        dict(receipt, approval=True), {}]:
            gateway.call.return_value = dict(request_id=intent['request_id'], result=invalid)
            check(channel.call('sohub_resolve', args)['isError'] and gateway.call.call_args.args[1] == intent)
        gateway.call.return_value = dict(request_id=str(uuid.uuid4()), result=receipt)
        check(channel.call('sohub_resolve', args)['isError'])
        gateway.call.side_effect = PermissionError('private exception')
        denied = channel.call('sohub_resolve', args)
        check(denied['isError'] and 'private exception' not in str(denied))
    finally:
        link.close()
    print('Exact session request closure, refusal and mismatched receipts passed.')


def reactions(root):
    """Route reactions to session MCP only, with no publication or delivery side effects."""
    gateway = Gateway.__new__(Gateway)
    gateway.refresh = Mock(return_value=dict(contact=str(uuid.uuid4()), instance=str(uuid.uuid4()),
                                            recipient=str(uuid.uuid4()), until=int(time.time())+86400))
    gateway.request = Mock()
    link = Workstation(root, gateway)
    channel = Channel(io.BytesIO(), link)
    message, peer, outgoing = (str(uuid.uuid4()) for _ in range(3))
    read = dict(message_id=message)
    data = dict(read, emojis=['👍🏾','❤️','👨‍👨‍👧‍👦','🏴‍☠️','🐈‍⬛','☀️','🐕','👏'], comment='Bravo 👩‍💻')
    update = dict(data, request=str(uuid.uuid4()), expires_at=stamp(time.time()+60), expected_revision=0)
    mine = dict(mine=True, revision=1, emojis=data['emojis'], comment=data['comment'])
    other = dict(mine=False, revision=2, emojis=['😃'])
    after = dict(id=message, reactions=[mine, other])

    def receipt(answer, key=None):
        body = dict(result=answer)
        if key:
            body['request_id'] = key
        gateway.request.return_value = dict(jsonrpc='2.0', id=key or 'list', result=dict(structuredContent=body))

    def verify(tool, args, expected):
        result = channel.call('sohub_'+tool, args)
        check(not result['isError'] and json.loads(result['content'][0]['text']) == expected)
        service,path,body,headers = gateway.request.call_args.args
        name = 'sohub_1_messages_'+tool+'_v1'
        params = json.loads(body)['params']
        check((service,path) == ('session','/mcp') and headers['Mcp-Name'] == params['name'] == name)
        return params['arguments']

    try:
        channel.seen = {message:'mobile', peer:'peer'}
        check(channel.call('sohub_reactions',read)['isError'])
        channel.ready.set()
        check(channel.call('sohub_react',update)['isError'])
        link.exchange.state['replies'] = [message]
        for target in [peer, outgoing]:
            check(channel.call('sohub_reactions',dict(read,message_id=target))['isError'])
        check(channel.call('sohub_react',dict(update, reply=message))['isError'])
        symbols = ['🎵'] + [chr(0x1F600+i//32)+'\u200d'+chr(0x1F600+i%32) for i in range(496)]
        check(channel.call('sohub_react',dict(update, emojis=symbols+['👍']))['isError'])
        check(not gateway.request.called)
        before = dict(id=message, reactions=[other])
        receipt(before)
        check(verify('reactions',read,before) == read)
        receipt(after, update['request'])
        check(verify('react',update,after) == dict(request_id=update['request'],expires_at=update['expires_at'],
                                                   expected_revision=0,input=data))
        clear = dict(read, request=str(uuid.uuid4()), expires_at=update['expires_at'], expected_revision=1, emojis=[])
        cleared = dict(id=message, reactions=[dict(mine=True,revision=2,emojis=[]),other])
        receipt(cleared, clear['request'])
        check(verify('react',clear,cleared)['input'] == dict(read,emojis=[]))
        check(gateway.request.call_count == 3 and 'recent' not in link.exchange.state)
        later = dict(cleared, superseded=True)
        receipt(later, update['request'])
        check(verify('react',update,later)['expected_revision'] == 0)
        receipt(later)
        check(channel.call('sohub_reactions',read)['isError'])

        for bad in [dict(after,id=peer), dict(after,reactions=[other]), dict(after,actor=peer),
                    dict(after,superseded=True), dict(later,superseded=1),
                    *[dict(after, reactions=items) for items in ([mine,mine], [mine,dict(other,emojis=[])],
                      [dict(mine,actor=message)], [dict(mine,revision=True)], [dict(mine,revision=2)],
                      [dict(mine,mine=1)], [dict(mine,emojis=['👍'])], [dict(mine,comment='wrong')])]]:
            receipt(bad, update['request'])
            check(channel.call('sohub_react',update)['isError'])
        receipt(after, str(uuid.uuid4()))
        check(channel.call('sohub_react',update)['isError'])
        gateway.request.reset_mock()
        gateway.request.side_effect = OSError('private exception')
        lost = channel.call('sohub_react',update)
        check(lost['isError'] and 'Do not replay' in str(lost) and gateway.request.call_count == 1)

        # A confirmed outgoing message can be inspected, never reused as a mobile parent.
        gateway.request.side_effect = None
        with patch.object(link.exchange,'record',return_value=outgoing) as record:
            check(not channel.call('sohub_post',dict(reply=message,message='OK'))['isError'])
            report = dict(reply=message, message='Four checks', operation=dict(
                state='running', percent=40, lot=dict(id=str(uuid.uuid4()), name='Review')))
            check(not channel.call('sohub_post', report)['isError'])
            intent = record.call_args.args[0]
            check(intent['input'] == dict(in_reply_to=message,
                  content=dict(type='text', version=1, text=report['message'], operation=report['operation'])))
            check(not channel.call('sohub_post', report)['isError'] and record.call_args.args[0] == intent)
            check(channel.call('sohub_post', dict(report, reply=outgoing))['isError'])
            check(record.call_count == 3 and 'Four checks' not in link.path.read_text())
        own = dict(id=outgoing,reactions=[])
        receipt(own)
        verify('reactions',dict(message_id=outgoing),own)
        check(channel.call('sohub_post',dict(reply=outgoing,message='No'))['isError'])
        check('Bravo' not in link.path.read_text())
    finally:
        link.close()
    print('Bound workstation reactions, exact receipts, clear, mismatches and no replay passed.')


def peer_resume(root):
    """Only a rejected peer read can renew the original binding and run once more."""
    factory = Mock()
    gateway = Gateway(root, factory)
    pin = {key: str(uuid.uuid4()) for key in ('contact', 'instance', 'recipient')}
    lease = dict(pin, until=int(time.time()) + 86400)
    gateway.refresh = Mock(return_value=lease)
    link = Workstation(root, gateway)
    channel = Channel(io.BytesIO(), link)
    channel.ready.set()
    grant = dict(id=str(uuid.uuid4()), peer_id=str(uuid.uuid4()), name='Peer')
    query = dict(dialogue_id=grant['id'])
    page = dict(items=[grant], messages=[], has_more=False)

    def response(status, data=None):
        reply = Mock(status=status)
        reply.getheader.side_effect = lambda name, default=None: 'application/json' if name == 'Content-Type' else default
        reply.read.return_value = json.dumps(data).encode()
        return reply

    def attempt(replies, renewals, kind='sohub_peers', args=query):
        link.refresh()
        gateway.refresh.reset_mock()
        factory.reset_mock()
        factory.return_value.getresponse.side_effect = replies
        result = channel.call(kind, args)
        check(gateway.refresh.call_count == renewals and factory.call_count == len(replies))
        return result

    try:
        rejected = response(401)
        allowed = response(200, dict(jsonrpc='2.0', id='list', result=dict(structuredContent=dict(result=page))))
        recovered = attempt([rejected, allowed], 1)
        check(not recovered['isError'] and json.loads(recovered['content'][0]['text'])
              == dict(contact=pin['contact'], **page))
        calls = factory.return_value.request.call_args_list
        check(calls[0] == calls[1] and json.loads(calls[0].kwargs['body'])['params']['arguments']
              == dict(query, receipts=True, paged=True))
        check(attempt([rejected, rejected], 1)['isError'])
        check(attempt([response(403)], 0)['isError'])
        check(attempt([TimeoutError()], 0)['isError'])
        preflight = dict(items=[grant], messages=[])
        listed = response(200, dict(jsonrpc='2.0', id='list', result=dict(structuredContent=dict(result=preflight))))
        check(attempt([listed, rejected], 0, 'sohub_peer_send', dict(query, text='Explicit'))['isError'])
        for refusal in (PermissionError(), dict(lease, contact=str(uuid.uuid4()))):
            gateway.refresh.side_effect = [lease, refusal]
            check(attempt([rejected], 1)['isError'] and link.exchange is None)
    finally:
        link.close()
    print('Peer renewal on first lookup, refusal, changed binding and no send replay passed.')


def recovery(root):
    """Run the retry policy against a simulated gateway and a controllable clock."""
    now = int(time.time())
    pin = {key: str(uuid.uuid4()) for key in ('contact', 'instance', 'recipient')}
    original = dict(pin, until=now+86400)
    gateway = Mock()
    gateway.refresh.return_value = original
    link = Workstation(root, gateway)
    try:
        with patch('workstation.time.time', return_value=now) as clock:
            link.refresh()
            check(link.refresh_at == now+3600)
            send = 'messages.send.v1'
            for operation, failure, attempts in [
                (send, TimeoutError, 2),
                (send, BlockingIOError, 1),
                (send, ValueError, 1),
                ('deliveries.dispatch.v1', ConnectionError, 1),
                ('agents.send.v1', TimeoutError, 2),
                (send, PermissionError, 1),
                ('agents.send.v1', PermissionError, 1),
            ]:
                gateway.call.reset_mock()
                gateway.call.side_effect = failure
                try:
                    link.call(operation, dict(expires_at=stamp(now+20)))
                    raise AssertionError('Expected an unavailable gateway')
                except failure:
                    pass
                check(gateway.call.call_count == attempts)
            check(link.refresh_at == 0)

            # A refused operation requires fresh authorization. No poll can switch the pinned destination.
            gateway.call.reset_mock()
            for change in [dict(until=now)] + [{key: str(uuid.uuid4())} for key in pin]:
                gateway.refresh.return_value = dict(original, **change)
                try:
                    link.step(lambda event: True)
                    raise AssertionError('Accepted unverified renewal')
                except ValueError:
                    pass
                check(link.exchange is None and not gateway.call.called)

            gateway.refresh.return_value = original
            link.refresh()
            clock.return_value = now+7200
            gateway.refresh.return_value = dict(original, instance=str(uuid.uuid4()))
            try:
                link.publish('reply',dict(reply=str(uuid.uuid4()),message='After sleep'))
                raise AssertionError('Accepted changed instance after sleep')
            except ValueError:
                pass
            check(link.exchange is None and not gateway.call.called)
            clock.return_value = now
            gateway.refresh.return_value = original
            link.refresh()
            check(link.exchange.state['binding'] == list(pin.values()))
            for duration, lifetime in [(20, 20), (3600, 86400)]:
                clock.return_value = now
                gateway.call.reset_mock()

                def disconnect(operation, params):
                    clock.return_value = now+duration
                    raise TimeoutError()

                gateway.call.side_effect = disconnect
                try:
                    link.call(send, dict(expires_at=stamp(now+lifetime)))
                    raise AssertionError('Late publication')
                except TimeoutError:
                    pass
                check(gateway.call.call_count == 1)
    finally:
        link.close()
    print('Bounded publication retry, refusal, deadline, renewal and binding checks passed.')


def enrollment(root, fingerprints):
    outer = root/'forge'
    outer.write_text('Basic dGVzdDprZXk=\n')
    outer.chmod(0o600)
    factory = Mock()
    response = factory.return_value.getresponse.return_value
    response.getheader.side_effect = lambda name, default=None: 'application/json' if name == 'Content-Type' else default
    receipt = {'receipt':'1'*32}
    response.status, response.read.return_value = 202, json.dumps(receipt).encode()
    gateway = Gateway(root, factory)
    proof = gateway.request_enrollment()
    body = json.dumps(fingerprints, sort_keys=True, separators=(',', ':')).encode()
    check(proof == dict(receipt, sha256=hashlib.sha256(body).hexdigest()))
    factory.assert_called_once_with(HUB, timeout=8)
    factory.return_value.request.assert_called_once_with('POST', INTAKE, body=body, headers={
        'Accept':'application/json', 'Content-Type':'application/json', 'Authorization':outer.read_text().strip()})
    for status, data, failure in [(401, receipt, PermissionError), (302, receipt, ValueError),
                                  (429, receipt, BlockingIOError), (200, receipt, ValueError),
                                  (202, dict(receipt, identity='admin'), ValueError)]:
        response.status, response.read.return_value = status, json.dumps(data).encode()
        try:
            gateway.request_enrollment()
            raise AssertionError('Accepted unconfirmed request')
        except failure:
            pass

    command = runpy.run_path(str(REMOTE.parent/'dev/enroll-workstation.py'))['command']
    inspect = ['--inspect', proof['receipt']]
    check(command(inspect, io.BytesIO())[0] == inspect)
    verified = ['--verified-request', 'Device Claude']
    check(command(verified, io.BytesIO(json.dumps(proof).encode()))[0] == verified)
    for args, data in [(['--inspect','../'], {}), (verified, receipt), (verified, fingerprints),
                       (['Device Claude'], proof), (['Device Claude'], dict(receipt, unverified=fingerprints))]:
        try:
            command(args, io.BytesIO(json.dumps(data).encode()))
            raise AssertionError('Accepted unreviewed document or invalid receipt')
        except SystemExit:
            pass
    print('Public request, independent digest, scoped inspection and invalid proof refusals passed.')


def pictures(root):
    image, attempt, message = [str(uuid.uuid4()) for _ in range(3)]
    data = (REMOTE.parents[1]/'web/icon-192.png').read_bytes()
    ticket = str(int(time.time())+120)+'.'+'1'*64
    metadata = dict(ticket=ticket, type='image/png', digest=hashlib.sha256(data).hexdigest())
    factory = Mock()
    gateway = Gateway(root, factory)

    def reply(content, mime):
        response = Mock(status=200)
        response.getheader.side_effect = lambda key, default=None: {
            'Content-Type': mime, 'Content-Length': str(len(content))}.get(key, default)
        response.read.side_effect = lambda size: content[:size]
        return response

    for changes, body, valid in [({}, data, True), (dict(ticket='../other'), data, False),
                                 (dict(type='image/webp'), data, False), ({}, data[:-1], False),
                                 (dict(digest='0'*64), data, False)]:
        factory.return_value.getresponse.side_effect = [
            reply(json.dumps(dict(metadata, **changes)).encode(), 'application/json'),
            reply(body, 'application/octet-stream')]
        try:
            check(gateway.photo(image, attempt) == ('image/png', data))
            assert valid
        except ValueError:
            assert not valid
    for call in factory.return_value.request.call_args_list:
        headers = call.kwargs['headers']
        check(call.args[0] == 'GET' and call.args[1] in ('/api/v1/images/'+image, '/api/v1/images/'+image+'?ticket='+ticket))
        check(headers['X-SoHub-Attempt'] == attempt and headers['X-SoHub-Authorization'] == 'Bearer '+keys(root)['host'])

    pinned = {key: str(uuid.uuid4()) for key in ('contact', 'instance', 'recipient')}
    gateway = Mock()
    gateway.refresh.return_value = dict(pinned, until=int(time.time())+3600, features=['paired-author','images'])
    gateway.photo.return_value = ('image/png', data)
    link = Workstation(root, gateway)
    try:
        link.refresh()
        link.settings = dict(image_limit=8388608, image='auto')
        link.call = Mock()
        link.collect(message, attempt, [image], time.time()+30)
        link.exchange.state['replies'] = [message]
        check(link.photo(message, image) == ('image/png', data))
        for parent, expiry in [(image, time.time()), (message, time.time()+601)]:
            with patch('workstation.time.time', return_value=expiry):
                try:
                    link.photo(parent, image)
                    raise AssertionError('Expired or unbound image')
                except ValueError:
                    pass
        check(not link.pictures)
        gateway.photo.side_effect = [('image/png', data), PermissionError()]
        try:
            link.collect(message, attempt, [image, message], time.time()+30)
            raise AssertionError('Partial photo set')
        except PermissionError:
            check(link.refresh_at == 0 and not link.pictures)
    finally:
        link.close()
    print('Host-only photo ticket, digest, entire batch, binding and expiry passed.')


def permission_channel(root):
    path = root/'README.md'
    path.write_text('Public document')
    path.chmod(0o600)
    policy = public_read(str(path))
    check(policy and policy.unchanged())
    check(not public_read(None) and not public_read(str(root/'keys.json')))
    (root/'LICENSE').symlink_to(path)
    check(not public_read(str(root/'LICENSE')))
    sink = io.BytesIO()
    link = Mock(require_confirmation=True, permissions=policy)
    for client, version, enabled in [('other', '2.1.234', False), ('claude-code', '2.1.233', False),
                                     ('claude-code', '2.1.234', True)]:
        channel = Channel(sink, link)
        request = dict(jsonrpc='2.0', method='initialize', id=1, params=dict(
            protocolVersion='2025-11-25', clientInfo=dict(name=client, version=version)))
        features = channel.handle(request)['result']['capabilities']['experimental']
        check(('claude/channel/permission' in features) == enabled)
    params = dict(request_id='abcde', tool_name='Read', description='Read file',
                  input_preview=json.dumps(dict(file_path=str(path))))
    notice = dict(jsonrpc='2.0', method='notifications/claude/channel/permission_request', params=params)
    check(channel.handle(notice) is None and not link.permission.called)
    channel.listener = Mock(ident=1)
    channel.ready.set()
    check(channel.handle(dict(notice, id=1))['error']['code'] == -32601 and not link.permission.called)
    check(channel.handle(notice) is None)
    link.permission.assert_called_once_with(params, channel.verdict)
    check(not channel.verdict('abcde', 'allow', time.time()-1))
    check(channel.verdict('abcde', 'deny', time.time()+10))
    check(json.loads(sink.getvalue()) == dict(jsonrpc='2.0', method='notifications/claude/channel/permission',
                                             params=dict(request_id='abcde', behavior='deny')))
    path.write_text('Changed')
    check(not policy.unchanged())
    print('Opt-in, supported client, active probe, native verdict and changed document checks passed.')


def offline(root):
    # Keep one intent when an acknowledgement is lost. After expiry never infer that it failed.
    lost = Mock()
    lost.state = {}
    lost.instance = lost.exchange.recipient = str(uuid.uuid4())
    lost.introduction = 'Ready'
    lost.call.side_effect = TimeoutError
    try:
        Workstation.introduce(lost)
        raise AssertionError('Expected interrupted first greeting')
    except TimeoutError:
        pass
    check('opening' in lost.state and lost.save.called)
    lost.state['opening']['expires_at'] = stamp(int(time.time()) - 1)
    Workstation.introduce(lost)
    Workstation.introduce(lost)
    check(lost.state == {'introduced':'unconfirmed'} and lost.call.call_count == 1)
    fingerprints = prepare(root)
    check(fingerprints == prepare(root) and all(len(x)==64 for x in fingerprints.values()))
    enrollment(root, fingerprints)
    standby = Standby(root)
    first = Workstation(root, None)
    standby.close()
    try:
        Workstation(root, None)
        raise AssertionError('Second reader')
    except BlockingIOError:
        pass
    first.close()
    with tempfile.TemporaryDirectory(dir=root) as work:
        resolution(Path(work))
    with tempfile.TemporaryDirectory(dir=root) as work:
        reactions(Path(work))
    recovery(root)
    permission_channel(root)
    for exercise in (pictures, peer_resume):
        with tempfile.TemporaryDirectory(dir=root) as work:
            directory = Path(work)
            prepare(directory)
            (directory/'forge').write_text('Basic dGVzdDprZXk=\n')
            (directory/'forge').chmod(0o600)
            exercise(directory)
    (root/'keys.json').chmod(0o644)
    try:
        keys(root)
        raise AssertionError('Readable workstation file')
    except ValueError:
        pass

    class Probe:
        require_confirmation = True
        started = threading.Event()

        def run(self, emit, stop):
            self.started.set()
            stop.wait(4)
    probe = Probe()
    out = io.BytesIO()
    channel = Channel(out, probe)
    channel.initialized = True
    channel.listener.start()
    try:
        check(not probe.started.wait(1.2))
        check(channel.call('sohub_peers', {})['isError'] and not probe.started.is_set())
        challenge = json.loads(out.getvalue())['params']['meta']['challenge']

        def confirm(value):
            return channel.handle(dict(jsonrpc='2.0', id=2, method='tools/call',
                                       params=dict(name='sohub_ready', arguments=dict(challenge=value))))
        check('error' in confirm(str(uuid.uuid4())) and not probe.started.is_set())
        for invalid in (' ', 'x'*161, challenge, 'two\nlines'):
            args = dict(challenge=challenge, introduction=invalid)
            check('error' in channel.handle(dict(jsonrpc='2.0', id=3, method='tools/call',
                params=dict(name='sohub_ready', arguments=args))) and not probe.started.is_set())
        check('result' in confirm(challenge) and probe.started.wait(1))
        check('error' in confirm(challenge))
        # A responding channel can still have an older catalogue with no peer support.
        tools = dict(jsonrpc='2.0', id=4, method='tools/list')
        peers = {'sohub_peers', 'sohub_peer_send'}
        check(peers <= {tool['name'] for tool in channel.handle(tools)['result']['tools']})
        probe.publish = Mock()
        with patch.dict(plugin['TOOLS']):
            for name in peers:
                del plugin['TOOLS'][name]
            available = {tool['name'] for tool in channel.handle(tools)['result']['tools']}
            check('sohub_post' in available and peers.isdisjoint(available))
            for name in peers:
                reply = channel.handle(dict(jsonrpc='2.0', id=5, method='tools/call', params=dict(name=name)))
                check(reply['error'] == dict(code=-32602, message='Unknown tool'))
            probe.publish.assert_not_called()
    finally:
        channel.stop.set()
        channel.listener.join(2)
    print('Single reader, file ownership, non-delivery on inactive channels and one-shot probe passed.')


with tempfile.TemporaryDirectory() as directory:
    (fixture if sys.argv[1:] == ['--fixture'] else offline)(Path(directory))
