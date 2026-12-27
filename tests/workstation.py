# @author Florent HAZARD <f.hazard@sowapps.com>
"""Validate the custom channel boundary and exercise the real hub in the offers suite."""
import io
import json
from pathlib import Path
import runpy
import sys
import tempfile
import threading
import time
import uuid
from unittest.mock import patch

REMOTE = Path(__file__).resolve().parents[1]/'scripts/remote'
sys.path.insert(0, str(REMOTE))
from workstation import Gateway, Workstation, Standby, prepare, keys, HUB, MCP
from exchange import check
Channel = runpy.run_path(str(REMOTE/'claude-channel.py'))['Channel']


class Fixture:
    def __init__(self, host, timeout):
        check(host in (HUB, MCP) and timeout < 10)
        self.host = host

    def request(self, method, path, body, headers):
        check(headers['Authorization'] == 'Basic dGVzdDprZXk=')
        check(headers['X-SoHub-Authorization'].startswith('Bearer sh_'))
        print(json.dumps([self.host, method, path, body.decode() if body is not None else None, headers]), flush=True)
        self.status, data = json.loads(input())
        self.data = data.encode()

    def getresponse(self):
        return self

    def read(self, length):
        return self.data[:length]

    def getheader(self, name, default=None):
        return 'application/json' if name == 'Content-Type' else default

    def close(self):
        pass


def fixture(root):
    secrets, message = json.loads(input())
    for name, value in [('forge','Basic dGVzdDprZXk=\n'), ('keys.json', json.dumps(secrets))]:
        file = root/name
        file.write_text(value)
        file.chmod(0o600)
    gateway = Gateway(root, Fixture)
    link = Workstation(root, gateway)
    events = []
    # Force both processes to report in the same server observation second.
    sample = time.time()
    with patch('workstation.time.time', return_value=sample):
        check(link.step(lambda event: events.append(event) is None))
    check([event['id'] for event in events] == [message])
    answer = dict(reply=message, message='Linked answer')
    receipt = link.publish('reply', answer)
    link.close()
    link = Workstation(root, gateway)
    with patch('workstation.time.time', return_value=sample):
        check(not link.step(lambda event: events.append(event) is None) and len(events)==1)
    check(link.publish('reply', answer) == receipt)
    link.publish('question', dict(reply=message, message='Choose a color', form=[
        dict(id='color', kind='single', required=True, label='Color', options=['Red','Blue'])]))
    link.publish('plan', dict(reply=message, message='One action', plan=dict(
        key='Integration', version=1, title='Integration', duration='5 min', progress='0 to 100%',
        lots=[dict(name='Check', result='Verify', duration='5 min')])))
    check('Linked answer' not in (root/'receipts.json').read_text())
    link.close()


def offline(root):
    fingerprints = prepare(root)
    check(fingerprints == prepare(root) and all(len(x)==64 for x in fingerprints.values()))
    standby = Standby(root)
    first = Workstation(root, None)
    standby.close()
    try:
        Workstation(root, None)
        raise AssertionError('Second reader')
    except BlockingIOError:
        pass
    first.close()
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
