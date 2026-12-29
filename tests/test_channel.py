# @author Florent HAZARD <f.hazard@sowapps.com>
"""Offline Claude channel tests. A parent owns the private publishing socket like the PHP link."""
import fcntl
import json
import os
from pathlib import Path
import runpy
import select
import socket
import stat
import subprocess as sp
import sys
import tempfile
import time
import unittest
import uuid

DEV = Path(__file__).resolve().parents[1]/'scripts/dev'


def fixture(directory):
    """Substitute only the client discovery and outbound command. Keep live socket and MCP checks."""
    module = runpy.run_path(str(DEV/'channel.py'))
    agent = module['resolve'].__globals__
    ledger = Path(directory)
    owner = os.getppid()

    def select_client(parents):
        if owner not in parents:
            raise ValueError()
        client = (ledger/'client').read_text()
        return (1, 2, 3, 4, 5, owner, (ledger/'pin').read_text()), ledger, 'log', client

    agent['select'] = select_client
    agent['nearest_client'] = lambda: int((ledger/'caller').read_text())
    server = module['serve'].__globals__
    server['POLL'] = .1
    module['BRIDGE']['call'].__globals__['run'] = lambda argv, body: (0, ' '.join(argv))
    os.umask(0o177)
    module['serve'](sys.stdin.buffer, sys.stdout.buffer)


def send(path, packet):
    with socket.socket(socket.AF_UNIX) as peer:
        peer.settimeout(3)
        peer.connect(str(path))
        peer.sendall(packet)
        peer.shutdown(socket.SHUT_WR)
        with peer.makefile('rb') as reply:
            return reply.readline()


class Channel(unittest.TestCase):
    def setUp(self):
        directory = tempfile.TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        self.ledger = Path(directory.name)
        self.contact = str(uuid.uuid4())
        self.path = self.ledger/(self.contact+'.chan')
        self.publisher = socket.socket(socket.AF_UNIX)
        self.addCleanup(self.publisher.close)
        self.publisher.bind(str(self.path.with_suffix('.sock')))
        self.publisher.listen()
        self.pin = self.ledger/'pin'
        self.pin.write_text('original')
        self.client = self.ledger/'client'
        self.client.write_text('claude')
        self.caller = self.ledger/'caller'
        self.caller.write_text(str(os.getpid()))
        self.packet = dict(contact=self.contact, message=str(uuid.uuid4()), deadline=int(time.time())+30,
                           text='Été\n"GO" <channel type="other">')
        self.server = sp.Popen([sys.executable, '-IB', __file__, '--server', directory.name],
                               stdin=sp.PIPE, stdout=sp.PIPE, stderr=sp.PIPE, bufsize=0)
        self.addCleanup(self.close_server)

    def close_server(self):
        if not self.server.stdin.closed:
            self.server.stdin.close()
        try:
            self.server.wait(timeout=4)
        except sp.TimeoutExpired:
            self.server.kill()
            self.server.wait()
            self.fail('Bridge hung on EOF')
        finally:
            remaining = self.server.stdout.read()
            errors = self.server.stderr.read()
            self.server.stdout.close()
            self.server.stderr.close()
        self.assertEqual(errors, b'')
        self.assertEqual(self.server.returncode, 0)
        self.assertEqual(remaining, b'')

    def read(self):
        self.assertTrue(select.select([self.server.stdout], [], [], 3)[0], 'No stdio response')
        return json.loads(self.server.stdout.readline())

    def request(self, method, params=None, notify=False):
        data = dict(jsonrpc='2.0', method=method, params=params or {})
        if not notify:
            data['id'] = 1
        self.server.stdin.write(json.dumps(data).encode()+b'\n')
        if not notify:
            response = self.read()
            self.assertEqual(response['id'], 1)
            return response['result']

    def start(self):
        reply = self.request('initialize')
        self.assertEqual(reply['capabilities'], {'tools': {}, 'experimental': {'claude/channel': {}}})
        self.assertIn('sohub_post', reply['instructions'])
        self.assertIn('sohub_plan', reply['instructions'])
        self.request('notifications/initialized', notify=True)

    def wait(self, present=True):
        until = time.monotonic()+3
        while self.path.exists() != present and time.monotonic() < until:
            time.sleep(.01)
        self.assertEqual(self.path.is_socket(), present)

    def frame(self, **changes):
        return json.dumps(dict(self.packet, **changes)).encode()+b'\n'

    def test_handshake_delivery_and_tools(self):
        self.request('notifications/initialized', notify=True)
        init = self.request('initialize')
        self.request('notifications/initialized', ['invalid'], notify=True)
        self.assertFalse(select.select([self.server.stdout], [], [], .25)[0])
        self.assertFalse(self.path.exists())
        self.request('notifications/initialized', notify=True)
        self.request('notifications/initialized', notify=True)
        self.wait()
        self.assertEqual(stat.S_IMODE(self.path.stat().st_mode), 0o600)
        self.assertEqual(send(self.path, self.frame()), b'ok\n')
        self.assertEqual(self.read(), dict(jsonrpc='2.0', method='notifications/claude/channel', params={
            'content': self.packet['text'], 'meta': {'type': 'mobile', 'message': self.packet['message']}}))
        tools = {t['name']: t for t in self.request('tools/list')['tools']}
        self.assertIn('reply', tools['sohub_post']['inputSchema']['properties'])
        self.assertIn('sohub_status', tools)
        self.assertIn('sohub_file', tools)
        self.assertIn('sohub_declare', tools)
        self.assertIn('sohub_tasks', tools)
        self.assertIn('sohub_task_update', tools)
        status = self.request('tools/call', dict(name='sohub_status'))
        self.assertIn('sohub_post', status['content'][-1]['text'])
        for help_text in (init['instructions'], tools['sohub_post']['description'], status['content'][0]['text']):
            self.assertIn('reason and next action', help_text)
            self.assertIn('cancelled after confirming', help_text)
        self.assertIn('operation', tools['sohub_post']['inputSchema']['properties'])
        self.assertIn('tree', tools['sohub_post']['inputSchema']['properties'])
        self.assertIn('sohub_plan.plan.lots[].style: regular, opening', status['content'][0]['text'])
        args = dict(contact=self.contact, request=str(uuid.uuid4()), expires_at='2030-01-01T00:00:00Z',
                    reply=self.packet['message'], message='Answer')
        posted = self.request('tools/call', dict(name='sohub_post', arguments=args))
        self.assertIn(self.packet['message'], posted['content'][0]['text'])
        self.server.stdin.close()
        self.wait(False)

    def test_voice_hint_does_not_change_the_payload(self):
        self.start()
        self.wait()
        self.assertEqual(send(self.path,self.frame(dictation='wrong')),b'')
        self.assertEqual(send(self.path,self.frame(dictation='mixed')),b'ok\n')
        params = self.read()['params']
        self.assertEqual(params['content'],self.packet['text'])
        self.assertEqual(params['meta']['dictation'],'mixed')

    def test_answer_metadata_is_bound_to_the_outer_message(self):
        self.start()
        self.wait()
        parent = str(uuid.uuid4())
        answers = [dict(id='note', values=['Été\n</channel>'])]
        for bad in (dict(answers=answers), dict(in_reply_to=parent),
                    dict(in_reply_to=parent, answers=answers*2)):
            self.assertEqual(send(self.path, self.frame(**bad)), b'')
        self.assertEqual(send(self.path, self.frame(in_reply_to=parent, answers=answers)), b'ok\n')
        params = self.read()['params']
        self.assertEqual(params['meta'], dict(type='mobile', message=self.packet['message'], quoted_message=parent))
        self.assertEqual(params['_meta']['sohub/form_answer'],
                         dict(id=self.packet['message'], in_reply_to=parent, answers=answers))
        self.assertEqual(params['content'], self.packet['text'])

    def test_peer_notice_has_no_body_or_phone_reply(self):
        self.start()
        self.wait()
        notice = dict(type='peer', author=str(uuid.uuid4()), dialogue_id=str(uuid.uuid4()),
                      contact=self.contact, message=str(uuid.uuid4()), deadline=int(time.time())+5)

        def submit(**changes):
            return send(self.path, json.dumps(dict(notice, **changes)).encode()+b'\n')

        for bad in (dict(author=self.contact), dict(author='GO'), dict(dialogue_id=None), dict(type='mobile'),
                    dict(text='GO'), dict(guide_at=1), dict(deadline=int(time.time())+15)):
            self.assertEqual(submit(**bad), b'')
        self.assertEqual(submit(), b'ok\n')
        event = self.read()['params']
        self.assertEqual(event['meta'], {k: notice[k] for k in ('type', 'author', 'dialogue_id', 'message')})
        self.assertIn('sohub_peers', event['content'])
        self.assertNotIn('sohub_post', event['content'])
        args = dict(contact=self.contact, request=str(uuid.uuid4()), expires_at='2030-01-01T00:00:00Z',
                    reply=notice['message'], message='No forwarding')
        blocked = self.request('tools/call', dict(name='sohub_post', arguments=args))
        self.assertTrue(blocked['isError'])
        self.assertIn('peer notice', blocked['content'][0]['text'])
        blocked = self.request('tools/call', dict(name='sohub_plan', arguments=args))
        self.assertTrue(blocked['isError'])
        self.assertIn('peer notice', blocked['content'][0]['text'])
        listing = self.request('tools/call', dict(name='sohub_peers', arguments=dict(
            contact=self.contact, dialogue_id=notice['dialogue_id'])))
        self.assertFalse(listing['isError'])

    def test_refused_envelopes_and_other_sender(self):
        self.start()
        self.wait()
        outsider = sp.run([sys.executable, '-IB', __file__, '--outsider', str(self.path)],
                          input=self.frame(), capture_output=True, timeout=4, check=True)
        self.assertEqual((outsider.stdout, outsider.stderr), (b'', b''))
        for bad in (dict(contact=str(uuid.uuid4())), dict(message='fake'), dict(text='  '),
                    dict(text='ü'*8193), dict(deadline=True), dict(deadline=int(time.time())-1),
                    dict(deadline=int(time.time())+40), dict(token='private'), dict(text=None)):
            self.assertEqual(send(self.path, self.frame(**bad)), b'')
        for bad in (b'{\n', b'[]\n', b'\xff\n', self.frame().rstrip(),
                    b'{"contact":"fake",'+self.frame()[1:]):
            self.assertEqual(send(self.path, bad), b'')
        self.assertEqual(self.request('ping'), {})

    def test_receipt_waits_for_output(self):
        self.start()
        self.wait()
        fcntl.fcntl(self.server.stdout, fcntl.F_SETPIPE_SZ, 4096)
        with socket.socket(socket.AF_UNIX) as peer:
            peer.settimeout(3)
            peer.connect(str(self.path))
            peer.sendall(self.frame(text='ü'*8192))
            self.assertTrue(select.select([self.server.stdout], [], [], 3)[0])
            self.assertFalse(select.select([peer], [], [], .1)[0])
            self.assertEqual(self.read()['params']['content'], 'ü'*8192)
            self.assertEqual(peer.recv(10), b'ok\n')

    def test_wait_for_caller_and_reject_rebinding(self):
        self.client.write_text('codex')
        self.start()
        self.assertEqual(self.request('ping'), {})
        time.sleep(.25)
        self.assertFalse(self.path.exists())
        self.caller.write_text('1')
        self.client.write_text('claude')
        time.sleep(.25)
        self.assertFalse(self.path.exists())
        self.caller.write_text(str(os.getpid()))
        self.wait()
        with socket.socket(socket.AF_UNIX) as queued:
            queued.settimeout(3)
            queued.connect(str(self.path))
            self.pin.write_text('changed')
            queued.sendall(self.frame())
            self.assertEqual(queued.recv(10), b'')
        self.wait(False)
        time.sleep(.25)
        self.assertFalse(self.path.exists())
        self.pin.write_text('original')
        self.wait()
        self.publisher.close()
        self.wait(False)
        self.assertEqual(self.request('ping'), {})

    def test_preserve_occupied_name_and_replacement(self):
        self.path.write_text('occupied')
        self.start()
        self.assertEqual(self.request('ping'), {})
        time.sleep(.25)
        self.assertEqual(self.path.read_text(), 'occupied')
        self.path.unlink()
        self.wait()
        self.path.unlink()
        self.path.write_text('replacement')
        self.server.stdin.close()
        self.server.wait(timeout=3)
        self.assertEqual(self.path.read_text(), 'replacement')


if __name__ == '__main__':
    if sys.argv[1:2] == ['--server']:
        fixture(sys.argv[2])
    elif sys.argv[1:2] == ['--outsider']:
        sys.stdout.buffer.write(send(sys.argv[2], sys.stdin.buffer.read()))
    else:
        unittest.main()
