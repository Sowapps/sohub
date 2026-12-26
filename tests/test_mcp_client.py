# @author Florent HAZARD <f.hazard@sowapps.com>
"""Offline exercises of the stdio MCP bridge, its caller check and launch options. No client or credentials."""
import io
from contextlib import redirect_stdout, redirect_stderr
import socket
from threading import Thread
import json
import os
from pathlib import Path
import runpy
import subprocess as sp
import sys
import tempfile
import unittest
import uuid
from unittest.mock import patch

DEV = Path(__file__).resolve().parents[1]/'scripts/dev'
BRIDGE = runpy.run_path(str(DEV/'sohub-mcp.py'))
AGENT = runpy.run_path(str(DEV/'agent.py'))
ADP = runpy.run_path(str(DEV/'adp.py'))
handle, serve = BRIDGE['handle'], BRIDGE['serve']
bridge = handle.__globals__
agent = AGENT['resolve'].__globals__


def request(method, params=None, identifier=1):
    return dict(jsonrpc='2.0', id=identifier, method=method, params=params or {})


def invoke(name, args):
    return handle(request('tools/call', dict(name=name, arguments=args)))['result']


def route(**extra):
    return dict(contact=str(uuid.uuid4()), request=str(uuid.uuid4()), expires_at='2030-01-01T00:00:00Z', **extra)


class Protocol(unittest.TestCase):
    def exchange(self, raw):
        sink = io.BytesIO()
        serve(io.BytesIO(raw), sink)
        return [json.loads(line) for line in sink.getvalue().splitlines()]

    def test_discovery_without_pairing(self):
        with patch.dict(bridge, run=lambda *_: self.fail('No adapter call expected')):
            answers = self.exchange(b''.join(json.dumps(item).encode()+b'\n' for item in (
                request('initialize', {'protocolVersion': '2025-06-18'}),
                {'jsonrpc': '2.0', 'method': 'notifications/initialized'},
                request('tools/list', identifier=2), request('ping', identifier=3))))
        self.assertEqual([1, 2, 3], [item['id'] for item in answers])
        self.assertEqual('2025-06-18', answers[0]['result']['protocolVersion'])
        self.assertEqual({'sohub_post', 'sohub_plan', 'sohub_start', 'sohub_status',
                          'sohub_peers', 'sohub_peer_send', 'sohub_question', 'sohub_route'},
                         {item['name'] for item in answers[1]['result']['tools']})

    def test_invalid_messages(self):
        for raw, code in ((b'{', -32700), (b'[]', -32600), (b'x'*(BRIDGE['LINE']+10), -32700),
                          (json.dumps(request('resources/list')).encode(), -32601),
                          (json.dumps(request('tools/call', {'name': 'sohub_confirm'})).encode(), -32602)):
            answer, = self.exchange(raw+b'\n')
            self.assertEqual(code, answer['error']['code'])

    def test_notification_never_publishes(self):
        message = dict(jsonrpc='2.0', method='tools/call', params={'name': 'sohub_status'})
        with patch.dict(bridge, run=lambda *_: self.fail('Published')):
            self.assertIsNone(handle(message))


class Dispatch(unittest.TestCase):
    def test_arguments_and_input(self):
        seen = []
        args = route()
        head = [args['contact'], args['request'], args['expires_at']]
        reply = str(uuid.uuid4())
        plan = dict(key='K', version=1, title='T', duration='1 h', progress='0',
                    lots=[dict(name='A', result='B', duration='1 h')])
        with patch.dict(bridge, run=lambda argv, body: seen.append((argv, body)) or (0, 'accepted')):
            self.assertFalse(invoke('sohub_post', dict(args, message='Été'))['isError'])
            invoke('sohub_post', dict(args, message='More', reply=reply))
            invoke('sohub_start', dict(args, title='Objective', estimate='5 min'))
            invoke('sohub_plan', dict(args, plan=plan))
            invoke('sohub_status', {})
        self.assertEqual((['post', *head], 'Été'.encode()), seen[0])
        self.assertEqual((['post', *head, reply], b'More'), seen[1])
        self.assertEqual((['start', *head], b'Objective\n5 min'), seen[2])
        self.assertEqual(['plan', *head], seen[3][0])
        self.assertEqual(plan, json.loads(seen[3][1]))
        self.assertEqual((['status'], b''), seen[4])

    def test_questions_and_dialogues(self):
        seen = []
        args = route()
        contact, grant = args['contact'], str(uuid.uuid4())
        field = dict(id='where', label='Where?', kind='text', required=True)
        with patch.dict(bridge, run=lambda argv, body: seen.append((argv, body)) or (0, 'ok')):
            invoke('sohub_route', dict(contact=contact))
            invoke('sohub_question', dict(args, message='Choose', form=[field]))
            invoke('sohub_peers', dict(contact=contact))
            invoke('sohub_peers', dict(contact=contact, dialogue_id=grant))
            invoke('sohub_peer_send', dict(args, dialogue_id=grant, text='One message'))
            self.assertTrue(invoke('sohub_peer_send', dict(args, dialogue_id=grant, text='No', target='another'))['isError'])
        self.assertEqual(len(seen), 5)
        self.assertEqual(['confirm',contact,'automatic','post'],seen[0][0])
        self.assertEqual(dict(text='Choose', form=[field]),json.loads(seen[1][1]))
        self.assertEqual((['peers', contact],b'{}'),seen[2])
        self.assertEqual({'dialogue_id':grant},json.loads(seen[3][1]))
        self.assertEqual(['peer-send',contact,args['request'],args['expires_at']],seen[4][0])
        self.assertEqual({'dialogue_id':grant,'text':'One message'},json.loads(seen[4][1]))

    def test_refused_before_adapter(self):
        with patch.dict(bridge, run=lambda *_: self.fail('Published')):
            for name, args in (('sohub_post', route()), ('sohub_post', route(message='  ')),
                               ('sohub_post', route(message='x', extra='y')), ('sohub_status', {'contact': 'x'}),
                               ('sohub_status', []), ('sohub_plan', route(plan='text')),
                               ('sohub_start', route(title='a\nb', estimate='c')),
                               ('sohub_post', dict(route(message='x'), contact='--mcp'))):
                self.assertTrue(invoke(name, args)['isError'], (name, args))

    def test_failure_and_timeout(self):
        with patch.dict(bridge, run=lambda *_: (3, 'Rate limited.')):
            self.assertEqual((True, 'Rate limited.'), (invoke('sohub_status', {})['isError'],
                                                     invoke('sohub_status', {})['content'][0]['text']))

        def late(*_):
            raise sp.TimeoutExpired('agent', 1)
        with patch.dict(bridge, run=late):
            self.assertIn('Outcome unknown', invoke('sohub_status', {})['content'][0]['text'])

    def test_unpaired_then_linked(self):
        with tempfile.TemporaryDirectory() as raw:
            fake, linked = Path(raw)/'agent.py', Path(raw)/'linked'
            fake.write_text('import sys\nfrom pathlib import Path\n'
                            'if not Path(__file__).with_name("linked").exists(): sys.exit("Channel unconfirmed.")\n'
                            'print(sys.argv[1:], sys.stdin.buffer.read())\n')
            with patch.dict(bridge, AGENT=fake):
                before = invoke('sohub_status', {})
                linked.touch()
                after = invoke('sohub_status', {})
        self.assertTrue(before['isError'])
        self.assertIn('Channel unconfirmed', before['content'][0]['text'])
        self.assertFalse(after['isError'])
        self.assertIn("['--mcp', 'status']", after['content'][0]['text'])


class PeerSocket(unittest.TestCase):
    def test_scoped_wire(self):
        contact, grant, request_id, message = [str(uuid.uuid4()) for _ in range(4)]
        expires = '2030-01-01T12:00:00Z'
        payload = {'dialogue_id':grant, 'text':'Explicit question'}
        with tempfile.TemporaryDirectory(prefix='sh-') as name, socket.socket(socket.AF_UNIX) as server:
            folder = Path(name)
            server.bind(str(folder/(contact+'.sock')))
            server.settimeout(4)
            server.listen()
            calls = []
            def relay():
                for line in (b'{"items":[],"messages":[]}\n', json.dumps({'id':message}).encode()+b'\n',
                             b'wait 5\n',b'stop\n'):
                    with server.accept()[0] as channel:
                        channel.settimeout(4)
                        with channel.makefile('rb') as conn:
                            calls.append(json.loads(conn.readline()))
                        channel.sendall(line)
            worker = Thread(target=relay)
            worker.start()
            call = AGENT['dialogue']
            output, errors = io.StringIO(), io.StringIO()
            with redirect_stdout(output), redirect_stderr(errors):
                self.assertEqual(call(folder,contact,{}),0)
                self.assertEqual(call(folder,contact,payload,request_id,expires),0)
                self.assertEqual(call(folder,contact,{}),3)
                self.assertEqual(call(folder,contact,{}),3)
                with self.assertRaises(ValueError):
                    call(folder,contact,dict(payload, target=contact),request_id,expires)
            worker.join(timeout=5)
            self.assertEqual(calls[0],dict(contact=contact, peer='list', arguments={}))
            self.assertEqual(calls[1],dict(contact=contact, peer='send',
                arguments=dict(request_id=request_id,expires_at=expires,input=payload)))
            self.assertEqual(len(calls),4)
            self.assertIn(message,output.getvalue())
            self.assertIn('Wait 5',errors.getvalue())
            self.assertIn('refused',errors.getvalue())


class Caller(unittest.TestCase):
    def nearest(self, chain):
        """chain lists (pid, executable) from the direct parent upward."""
        pids = [pid for pid, _ in chain]+[1]
        exes = {'/proc/%d/exe' % pid: exe for pid, exe in chain}
        with patch('os.getppid', return_value=pids[0]), patch('os.readlink', side_effect=exes.__getitem__), \
                patch.dict(agent, parent_of=lambda pid: pids[pids.index(pid)+1]):
            return AGENT['nearest_client']()

    def test_nearest_client(self):
        versions = str(Path.home()/'.local/share/claude/versions/2.0.0')
        self.assertEqual(20, self.nearest([(10, '/usr/bin/python3'), (20, '/opt/codex'), (30, '/opt/claude')]))
        self.assertEqual(20, self.nearest([(20, versions+' (deleted)'), (30, '/opt/codex')]))
        with self.assertRaises(ValueError):
            self.nearest([(10, '/usr/bin/bash')])

    def test_bridge_refuses_outer_pairing(self):
        def selected(_):
            return (1, 2, 3, 4, 5, '30'), Path('/nowhere'), 'log', 'claude'
        with patch.dict(agent, MCP=True, select=selected, nearest_client=lambda: 20):
            with self.assertRaisesRegex(ValueError, 'Another client'):
                AGENT['resolve']()

    def test_two_ancestors_are_ambiguous(self):
        pins = [((0, 0, 0, 0, 0, pid),) for pid in (7, 8)]
        with patch.dict(agent, candidates=lambda: pins):
            with self.assertRaises(ValueError):
                AGENT['select']({7, 8})


class Launch(unittest.TestCase):
    def test_exact_paired_terminal(self):
        thread = str(uuid.uuid4())
        cfg = {'log':'rollout-date-'+thread+'.jsonl','client':'codex','socket':'/tmp/unused'}
        links = dict(BASE=DEV, profiles=lambda:['profile'], load=lambda *a, **k:cfg,
                     identity=lambda _:('server','session'), active=lambda _:True)
        paired = ADP['paired_terminal']
        self.assertIsNone(paired(links,'claude',thread))
        self.assertIsNone(paired(links,'codex',str(uuid.uuid4())))
        with patch.dict(paired.__globals__, same_conversation=lambda *_: True):
            expected = ('profile','/tmp/unused',('server','session'))
            self.assertEqual(paired(links,'codex',thread), expected)
            self.assertEqual(paired(dict(links,active=lambda _:False),'codex',thread), expected)
            with self.assertRaises(ValueError):
                paired(dict(links,profiles=lambda:['one','two'],identity=lambda _:('server',str(uuid.uuid4()))),
                       'codex',thread)
        with patch.dict(paired.__globals__, same_conversation=lambda *_: False):
            with self.assertRaises(ValueError):
                paired(links,'codex',thread)
            self.assertIsNone(paired(dict(links,active=lambda _:False),'codex',thread))


    def test_codex_keeps_thread_last_and_approvals(self):
        thread = str(uuid.uuid4())
        command = ADP['codex_command'](thread)
        self.assertEqual(['codex', 'resume'], command[:2])
        self.assertEqual(thread, command[-1])
        self.assertIn('mcp_servers.sohub_session.args='+json.dumps(['-IB', str(DEV/'sohub-mcp.py')]), command)
        self.assertFalse([item for item in command if 'approval' in item or 'bypass' in item])

    def test_claude_adds_one_server(self):
        option, value = ADP['claude_mcp']()
        self.assertEqual('--mcp-config', option)
        self.assertEqual(sys.executable, json.loads(value)['mcpServers']['sohub-session']['command'])
        thread = str(uuid.uuid4())
        with patch.dict(ADP['claude_terminal'].__globals__, claude_options=lambda *_: [],
                        claude_socket=lambda _: '/tmp/s'), patch('shutil.which', return_value='/opt/claude'):
            command = ADP['claude_terminal'](Path('/tmp'), thread)
        start = command.index('/opt/claude')
        self.assertEqual([option, value, '--resume', thread], command[start+1:start+5])


if __name__ == '__main__':
    os.umask(0o077)
    unittest.main()
