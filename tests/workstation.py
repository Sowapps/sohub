# @author Florent HAZARD <f.hazard@sowapps.com>
"""Validate the custom channel boundary and exercise the real hub in the offers suite."""
import http.client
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
from workstation import Gateway, Workstation, Standby, prepare, keys, HUB, MCP, INTAKE
from exchange import check, stamp
Channel = runpy.run_path(str(REMOTE/'claude-channel.py'))['Channel']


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
        self.status, data = json.loads(input())
        self.data = data.encode()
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
        return 'application/json' if name == 'Content-Type' else default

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
    answer = dict(reply=message, message='Linked answer')
    receipt = link.publish('reply', answer)
    check(Fixture.retry is None)
    link.close()
    link = Workstation(root, gateway)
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
    link.publish('plan', dict(reply=message, message='One action', plan=dict(
        key='Integration', version=1, title='Integration', duration='5 min', progress='0 to 100%',
        lots=[dict(name='Check', result='Verify', duration='5 min')])))
    # While the workstation sleeps the simulated phone answers and both access contexts expire.
    print(json.dumps(['answer']), flush=True)
    question, selection = json.loads(input())
    link.refresh_at = 0
    check(link.step(lambda event: events.append(event) is None))
    check([event['id'] for event in events] == [message, selection])
    check(events[-1]['quoted_message'] == question and events[-1]['text'].startswith('Color: "Blue"'))
    link.publish('reply', dict(reply=selection, message='Selection received'))
    check(not link.step(lambda event: events.append(event) is None) and len(events) == 2)
    for phrase in ('Linked answer', 'Choose a color', 'Blue', 'Selection received'):
        check(phrase not in (root/'receipts.json').read_text())
    link.close()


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
                (send, PermissionError, 1),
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


def offline(root):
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
    recovery(root)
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
        challenge = json.loads(out.getvalue())['params']['meta']['challenge']

        def confirm(value):
            return channel.handle(dict(jsonrpc='2.0', id=2, method='tools/call',
                                       params=dict(name='sohub_ready', arguments=dict(challenge=value))))
        check('error' in confirm(str(uuid.uuid4())) and not probe.started.is_set())
        check('result' in confirm(challenge) and probe.started.wait(1))
        check('error' in confirm(challenge))
    finally:
        channel.stop.set()
        channel.listener.join(2)
    print('Single reader, file ownership, non-delivery on inactive channels and one-shot probe passed.')


with tempfile.TemporaryDirectory() as directory:
    (fixture if sys.argv[1:] == ['--fixture'] else offline)(Path(directory))
