# @author Florent HAZARD <f.hazard@sowapps.com>
"""Offline exercises of the stdio MCP bridge, its caller check and launch options. No client or credentials."""
import base64
import hashlib
import io
from concurrent.futures import ThreadPoolExecutor
from contextlib import redirect_stdout, redirect_stderr
from copy import deepcopy
import socket
from threading import Thread
import json
import os
from pathlib import Path
import runpy
import subprocess as sp
import sys
import tempfile
import time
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
ACTION = dict(id='action', label='OS v1.2.3', kind='single', required=True, options=['Mettre en production'],
              action=dict(key='os-release', version=1))
NOTE = dict(id='note', label='Note', kind='text', required=False)


def request(method, params=None, identifier=1):
    return dict(jsonrpc='2.0', id=identifier, method=method, params=params or {})


def invoke(name, args):
    return handle(request('tools/call', dict(name=name, arguments=args)))['result']


def route(**extra):
    return dict(contact=str(uuid.uuid4()), request=str(uuid.uuid4()), expires_at='2030-01-01T00:00:00Z', **extra)


class Protocol(unittest.TestCase):
    def test_private_work_reminder(self):
        uid = lambda: str(uuid.uuid4())
        latest = dict(report_id=uid(),reported_at='2027-01-02T00:00:00Z')
        lot = dict(id=uid(),name='Private',phase='Recette',position=1,total=2,state='waiting',**latest)
        work = dict(id=uid(),title='Private work',state='running',lots=[lot],reminders=[lot['report_id']],**latest)
        answer = dict(actions=[],items=[],work=work)
        render = BRIDGE['EXCHANGE']['reminder_text']
        self.assertIn('lot 1',render(answer))
        self.assertNotIn('Private work',render(answer))
        output = io.StringIO()
        with patch.dict(agent,private_reader=lambda *args:('paired',lambda:True)), patch('socket.socket') as sock:
            channel = sock.return_value.__enter__.return_value
            channel.makefile.return_value.__enter__.return_value.readline.return_value = json.dumps(answer).encode()+b'\n'
            with redirect_stdout(output):
                AGENT['remind_author']((None,uid()),None,None)
            self.assertIn('lot 1',output.getvalue())
            self.assertEqual(json.loads(channel.sendall.call_args.args[0])['arguments'],dict(work=True))
        work['reminders']=[uid()]
        with self.assertRaises(ValueError):
            render(answer)
        work['reminders']=[]
        self.assertEqual(render(answer),'')

    def test_short_channel_resume(self):
        remote = runpy.run_path(str(DEV.parent/'remote/claude-channel.py'))
        uid = lambda: str(uuid.uuid4())
        work = dict(id=uid(),title='Check',state='waiting',short='update',lots=[],
                    reported_at='2027-01-02T00:00:00Z',report_id=uid())
        answer = dict(result=dict(actions=[],items=[],work=work))
        link = BRIDGE['EXCHANGE']['Exchange'](lambda op,params:answer,uid(),uid(),uid())
        channel = remote['Channel'](io.BytesIO(),link)
        reply = dict(reply=work['id'],message='Done',operation=dict(title='Check',short='update',state='completed'))
        self.assertFalse(channel.call('sohub_tasks',dict(work=True))['isError'])
        with patch.object(link,'record',return_value=uid()) as record:
            self.assertTrue(channel.call('sohub_post',reply)['isError'])
            link.state['replies']=[work['id']]
            self.assertFalse(channel.call('sohub_post',reply)['isError'])
            self.assertTrue(channel.call('sohub_post',dict(reply=work['id'],message='Free reply'))['isError'])
            answer['result']['work']=None
            self.assertTrue(channel.call('sohub_post',reply)['isError'])
            record.assert_called_once()

    def test_short_operation(self):
        body = dict(state='running',title='Short check',short='start')
        post = route(message='Taking it on',reply=str(uuid.uuid4()),operation=body)
        self.assertEqual(json.loads(BRIDGE['post'](post)[1])['operation'],body)
        resume = dict(body,state='blocked',short='update')
        self.assertEqual(json.loads(BRIDGE['post'](dict(post,operation=resume))[1])['operation'],resume)
        with self.assertRaises(ValueError):
            BRIDGE['post'](dict(post,operation=dict(resume,state='completed',percent=40)))
        for invalid in [dict(body,state='completed'),dict(short='start',state='running'),dict(body,short='retry')]:
            with self.assertRaises(ValueError):
                BRIDGE['post'](dict(post,operation=invalid))

    def test_authored_work(self):
        exchange = BRIDGE['EXCHANGE']
        query = exchange['task_request']('tasks',dict(work=True))
        self.assertEqual(exchange['task_request']('tasks',query,reply=str(uuid.uuid4())),query)
        work = dict(id=str(uuid.uuid4()),title='Review',report_id=str(uuid.uuid4()),state='running',
                    reported_at='2027-01-02T00:00:00Z',lots=[])
        answer = dict(actions=[],items=[],work=work)
        exchange['task_receipt']('tasks',query,answer)
        remote = runpy.run_path(str(DEV.parent/'remote/claude-channel.py'))
        calls = []
        def call(op, params):
            calls.append((op,params))
            return dict(result=answer)
        link = exchange['Exchange'](call,*(str(uuid.uuid4()) for _ in range(3)))
        channel = remote['Channel'](io.BytesIO(),link)
        self.assertEqual(json.loads(channel.call('sohub_tasks',query)['content'][0]['text']),answer)
        self.assertFalse(channel.seen)
        for invalid in [{},dict(work=True,reply=work['id']),dict(task_id=work['id'])]:
            self.assertTrue(channel.call('sohub_tasks',invalid)['isError'])
        channel.stop.set()
        self.assertTrue(channel.call('sohub_tasks',query)['isError'])
        self.assertEqual(calls,[('tasks.list.v1',query)])
        for invalid in [dict(work=True,cursor=str(uuid.uuid4())),dict(work=1)]:
            with self.assertRaises(ValueError):
                exchange['task_request']('tasks',invalid)
        with self.assertRaises(ValueError):
            exchange['task_receipt']('tasks',query,dict(answer,work=dict(work,lots=[{}])))

    def test_scoped_guides_and_lot_completion(self):
        exchange = BRIDGE['EXCHANGE']
        query = exchange['task_request']('tasks',dict(guides=True))
        guide = dict(module='night',version=1,text=dict(fr='Nuit',en='Night'))
        reply = dict(actions=[],items=[],guides=[guide])
        exchange['task_receipt']('tasks',query,reply)
        with self.assertRaises(ValueError):
            exchange['task_receipt']('tasks',query,dict(reply,guides=[dict(guide,module='php')]))
        lot = dict(id='00000000-0000-4000-8000-000000000001',name='Read',position=1,total=2,
                   state='completed',phase='Recette')
        report = dict(state='running',percent=50,lot=lot,label='Lot 1/2 · Recette')
        self.assertEqual(exchange['operation_report'](report),report)
        with self.assertRaises(ValueError):
            exchange['operation_report'](dict(report,state='completed',percent=100))
        self.assertEqual(exchange['operation_report'](dict(state='completed',percent=100))['state'],'completed')
        with self.assertRaises(ValueError):
            exchange['operation_report'](dict(report,label='Lot 2/2 · Recette'))

    def test_calendar_tree(self):
        nodes = [dict(level=1,name='Plan',icon='branch',expanded=True),dict(level=2,name='Today')]
        args = route(message='Plan for today', reply=str(uuid.uuid4()), tree=dict(title='Calendar',items=nodes))
        command, body = BRIDGE['post'](args)
        self.assertEqual(command, ['tree',args['contact'],args['request'],args['expires_at']])
        self.assertEqual(json.loads(body),dict(text=args['message'],tree=args['tree'],reply=args['reply']))
        remote = dict(message=args['message'],reply=args['reply'],tree=args['tree'])
        self.assertEqual(BRIDGE['EXCHANGE']['content']('reply',remote)['tree'],args['tree'])
        for invalid in [dict(operation={'state':'running'}),dict(actions={}),dict(tree=dict(title='Empty',items=[]))]:
            with self.assertRaises(ValueError):
                BRIDGE['post'](dict(args,**invalid))
        for invalid in [dict(icon='bogus'),dict(level=3),dict(level=True),dict(expanded=True),
                        dict(name='a\nb'),dict(status='other'),dict(url='https://example.org')]:
            nodes[-1] = dict(dict(level=2,name='Today'),**invalid)
            with self.assertRaises(ValueError):
                BRIDGE['post'](args)
            with self.assertRaises(ValueError):
                BRIDGE['EXCHANGE']['content']('reply',remote)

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
        guide = BRIDGE['EXCHANGE']['TERMINAL_PLAN']
        self.assertIn(guide, answers[0]['result']['instructions'])
        descriptions = {entry['name']:entry['description'] for entry in answers[1]['result']['tools']}
        self.assertIn(guide, descriptions['sohub_plan'])
        for help_text in (answers[0]['result']['instructions'], descriptions['sohub_post']):
            self.assertIn('Use blocked for an unresolved obstacle',help_text)
            self.assertIn('Reserve waiting for an expected pause',help_text)
            self.assertNotIn('When blocked use waiting',help_text)
            for term in ('sohub_post', 'operation', 'GO answer', 'short label', 'waiting', 'reason and next action',
                         'percent unless measured', 'completed', 'failed', 'cancelled', 'Never duplicate'):
                self.assertIn(term, help_text)
        schemas = {entry['name']:entry['inputSchema']['properties'] for entry in answers[1]['result']['tools']}
        self.assertEqual({'contact', 'reply', 'image_id'}, set(schemas['sohub_photo']))
        post = next(tool for tool in answers[1]['result']['tools'] if tool['name'] == 'sohub_post')
        self.assertIn('each lot start and finish', post['description'])
        self.assertIn('every 20 minutes including waits', post['description'])
        operation = schemas['sohub_post']['operation']
        self.assertEqual(['state'], operation['required'])
        self.assertEqual({'state', 'title', 'label', 'percent', 'lot', 'short'}, set(operation['properties']))
        progress_lot = operation['properties']['lot']
        self.assertEqual({'id', 'name'}, set(progress_lot['required']))
        self.assertEqual('uuid', progress_lot['properties']['id']['format'])
        self.assertFalse(progress_lot['additionalProperties'])
        self.assertIn('reason', operation['properties']['label']['description'])
        lot = schemas['sohub_plan']['plan']['properties']['lots']['items']
        self.assertEqual(['regular', 'opening'], lot['properties']['style']['enum'])
        self.assertNotIn('preview', schemas['sohub_plan']['plan']['required'])
        self.assertEqual(240, schemas['sohub_plan']['plan']['properties']['preview']['maxLength'])
        self.assertEqual({'sohub_post', 'sohub_plan', 'sohub_start', 'sohub_status', 'sohub_file', 'sohub_message', 'sohub_photo', 'sohub_captures',
                          'sohub_reception', 'sohub_declare', 'sohub_tasks', 'sohub_task_update', 'sohub_reactions', 'sohub_react',
                          'sohub_peers', 'sohub_peer_send', 'sohub_question', 'sohub_resolve', 'sohub_route'},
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
    def test_reception_read_only(self):
        query = dict(contact=str(uuid.uuid4()), kind='form_file', bytes=20)
        with patch.dict(bridge, run=lambda *_: self.fail('Invalid simulation reached relay')):
            for change in (dict(path='/tmp'), dict(kind='url'), dict(bytes=-1), dict(bytes=True), dict(bytes=8388609)):
                self.assertTrue(invoke('sohub_reception', dict(query, **change))['isError'])
        self.assertEqual(BRIDGE['reception'](query), (['reception', query['contact'], 'form_file', '20'], b''))

    def test_status_uses_loaded_schemas(self):
        tools = deepcopy(bridge['TOOLS'])
        post = tools['sohub_post']['schema']['properties']
        plan = tools['sohub_plan']['schema']['properties']['plan']['properties']
        lot = plan['lots']['items']['properties']
        with patch.dict(bridge, TOOLS=tools, run=lambda *_: (0, 'Paired')):
            details = invoke('sohub_status', {})['content'][0]['text']
            self.assertIn('sohub_post.operation: state, title, label, percent, lot', details)
            self.assertIn('sohub_plan.plan.lots[].style: regular, opening', details)
            self.assertIn('read-only preview', details)
            self.assertIn('GON answer for tonight at 23:00', details)
            self.assertIn('reason and next action', details)
            del post['operation']['properties']['label']
            lot['style']['enum'] = ['regular']
            details = invoke('sohub_status', {})['content'][0]['text']
            self.assertIn('sohub_post.operation: state, title, percent', details)
            self.assertNotIn('label', details)
            self.assertNotIn('opening', details)
            del post['operation'], lot['style'], plan['preview'], plan['night_start']
            details = invoke('sohub_status', {})['content'][0]['text']
            self.assertIn('sohub_post.operation: absent', details)
            self.assertIn('sohub_plan.plan.lots[].style: absent', details)
            self.assertIn('sohub_plan.plan.preview: absent', details)
            self.assertIn('sohub_plan.plan.night_start: absent', details)
            self.assertNotIn('reason and next action', details)
            del tools['sohub_post'], tools['sohub_plan']
            self.assertEqual(details, invoke('sohub_status', {})['content'][0]['text'])

    def test_operation_reports(self):
        args = route(message='Initial review')
        sent = []
        lot = dict(id=str(uuid.uuid4()), name='Review')
        opening = dict(title='Checks', state='waiting', label='Checking', percent=0, lot=lot)
        with patch.dict(bridge, run=lambda argv, body: sent.append((argv, json.loads(body))) or (0, 'accepted')):
            self.assertFalse(invoke('sohub_post', dict(args, operation=opening))['isError'])
            self.assertEqual(sent[-1], (['operation', args['contact'], args['request'], args['expires_at']],
                                        dict(text=args['message'], operation=opening)))
            for value in [dict(state='running'), dict(opening, state='completed')]:
                self.assertTrue(invoke('sohub_post', dict(args, operation=value))['isError'])
            args['reply'] = str(uuid.uuid4())
            for state in ('running','waiting','failed','cancelled','completed'):
                report = dict(state=state, percent=100)
                if state != 'running':
                    report['lot'] = lot
                self.assertFalse(invoke('sohub_post', dict(args, operation=report))['isError'])
                self.assertEqual(sent[-1][1], dict(text=args['message'], reply=args['reply'], operation=report))
            for value in [None, {}, dict(state='approved'), dict(opening, title=' '), dict(opening, label='a\nb'),
                          dict(opening, percent=True), dict(opening, percent=101), dict(opening, percent=-1),
                          dict(opening, title='x'*121), dict(opening, target='other')]:
                self.assertTrue(invoke('sohub_post', dict(args, operation=value))['isError'])
            for bad in [None, [], {}, dict(name='Review'), dict(id=lot['id']), dict(lot,id='Review'),
                        dict(lot,id='AAAA0000-0000-4000-8000-000000000001'), dict(lot,name=' '),
                        dict(lot,name='Line\nbreak'), dict(lot,name='x'*121), dict(lot,state='completed')]:
                self.assertTrue(invoke('sohub_post', dict(args, operation=dict(opening,lot=bad)))['isError'])
            self.assertTrue(invoke('sohub_post', dict(args, operation=opening, actions={}))['isError'])
            self.assertTrue(invoke('sohub_post', dict(args, operation=opening, reply=''))['isError'])
            self.assertEqual(len(sent), 6)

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
        group = dict(layout='card',items=[dict(kind='download',label='Get app',url='https://example.test/a.apk')])
        with patch.dict(bridge, run=lambda argv, body: seen.append((argv, body)) or (0, 'accepted')):
            self.assertFalse(invoke('sohub_post', dict(args, message='Build',actions=group))['isError'])
            self.assertEqual(['actions', *head],seen[-1][0])
            self.assertEqual(dict(text='Build',actions=group),json.loads(seen[-1][1]))
            group['items'][0]['url']='file:///test'
            self.assertTrue(invoke('sohub_post',dict(args,message='Build',actions=group))['isError'])
            self.assertEqual(6,len(seen))

    def test_linked_plan(self):
        source, image = str(uuid.uuid4()), str(uuid.uuid4())
        plan = dict(key='K', version=1, title='T', duration='1 h', progress='0',
                    lots=[dict(name='A', result='B', duration='1 h')])
        seen = []
        def capture(argv, raw):
            self.assertEqual('plan',argv[0])
            seen.append(json.loads(AGENT['proposal'](raw)))
            return 0,'accepted'
        with patch.dict(bridge, run=capture):
            for extra in ({}, {'reply':source}, {'message':'**Report**'},
                          {'reply':source,'message':'**Report**','images':[image]}):
                self.assertFalse(invoke('sohub_plan',route(plan=plan,**extra))['isError'])
            self.assertTrue(invoke('sohub_plan',route(plan=plan,images=[image]))['isError'])
            self.assertTrue(invoke('sohub_plan',route(plan=dict(plan=plan,reply=source)))['isError'])
            duplicate = invoke('sohub_plan', route(plan=plan, reply=source, message=seen[1]['text']))
            self.assertTrue(duplicate['isError'])
            self.assertIn('nothing sent', duplicate['content'][0]['text'])
        legacy, linked, spontaneous, complete = seen
        self.assertEqual(['GO'], legacy['form'][0]['options'])
        self.assertNotIn('caption',legacy)
        self.assertEqual(linked,dict(legacy,caption=False,reply=source))
        self.assertEqual(spontaneous,dict(legacy,caption=True,text='**Report**'))
        self.assertEqual(complete,dict(spontaneous,reply=source,images=[image]))
        self.assertEqual(complete['text'], '**Report**')
        with patch.dict(bridge, run=capture):
            night = dict(plan, night_start='23:00')
            self.assertFalse(invoke('sohub_plan',route(plan=night,reply=source))['isError'])
            self.assertEqual(seen[-1]['form'][0]['options'], ['GO','GON'])
            self.assertEqual(seen[-1]['form'][0]['plan'], night)
            self.assertEqual(seen[-1]['reply'], source)
            for invalid in [dict(night,preview='Read'),dict(plan,night_start='22:30'),dict(plan,night_start=True)]:
                self.assertTrue(invoke('sohub_plan',route(plan=invalid,reply=source))['isError'])
            self.assertEqual(len(seen),5)
        for extra in ({'reply':'bad'}, {'images':[image]}, {'reply':source,'images':[image,image]},
                      {'reply':source,'images':['/tmp/example.png']}, {'message':' '}, {'target':source}):
            with self.assertRaises(ValueError):
                AGENT['proposal'](json.dumps(dict(plan=plan,**extra)).encode())

    def test_plan_receipts_follow_the_verified_route(self):
        source = str(uuid.uuid4())
        plan = dict(key='K', title='Mobile', version=1, duration='1 h', progress='0',
                    lots=[dict(name='A', result='B', duration='1 h')])
        for client, channel in [('codex', False), ('claude', False), ('claude', True)]:
            with self.subTest(client=client, channel=channel), tempfile.TemporaryDirectory() as folder, \
                    patch('subprocess.run') as publish, patch.dict(os.environ, {}, clear=True):
                ledger = Path(folder)/'ledger'
                ledger.mkdir()
                if channel:
                    os.environ['SOHUB_REMOTE_LEDGER'] = str(ledger)
                contact = str(uuid.uuid4())
                pin = [1, 2, 'thread', 3, channel]
                binding = (ledger, contact, client, pin)

                def run(argv, body):
                    with redirect_stdout(io.StringIO()) as out, patch.object(sys, 'stdin', io.TextIOWrapper(io.BytesIO(body))):
                        code = AGENT['main'](argv)
                    return code, out.getvalue()

                def send(**extra):
                    expiry = time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime(time.time()+60))
                    return invoke('sohub_plan', dict(route(), contact=contact, expires_at=expiry, plan=plan, **extra))

                with patch.dict(agent, resolve=lambda:binding, MCP=True), patch.dict(bridge, run=run):
                    status = invoke('sohub_status', {})['content'][0]['text']
                    self.assertIn(AGENT['EXCHANGE']['PLAN_GUIDE'], status)
                    final = 'post' if channel else 'automatic'
                    self.assertIn('final='+final, status)
                    confirmation = invoke('sohub_route', dict(contact=contact, final=final))
                    self.assertFalse(confirmation['isError'])
                    route_file = (ledger if channel else ledger.parent)/('agent-'+contact+'.json')
                    route_file.chmod(0o600)
                    publish.assert_not_called()
                    publish.return_value.returncode = 0
                    linked = send(reply=source)['content'][0]['text']
                    self.assertIn('linked to '+source, linked)
                    self.assertIn('no automatic final' if channel else 'suppressed for this parent only', linked)
                    self.assertEqual(json.loads(publish.call_args.kwargs['input'])['reply'], source)
                    independent = send()['content'][0]['text']
                    self.assertIn('Unlinked plan', independent)
                    self.assertIn('no automatic final' if channel else 'No automatic final suppressed', independent)
                    self.assertNotIn('reply', json.loads(publish.call_args.kwargs['input']))
                    publish.return_value.returncode = 3
                    refused = send(reply=source)
                    self.assertTrue(refused['isError'])
                    self.assertNotIn('suppressed', refused['content'][0]['text'])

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
            for key in ('message_id', 'before_id'):
                query = dict(contact=contact, dialogue_id=grant, **{key:args['request']})
                self.assertFalse(invoke('sohub_peers', query)['isError'])
                self.assertEqual(json.loads(seen[-1][1]), dict(dialogue_id=grant, **{key:args['request']}))
            for invalid in [dict(message_id=grant), dict(dialogue_id=grant, before_id='invalid'),
                            dict(dialogue_id=grant, message_id=grant, before_id=grant)]:
                self.assertTrue(invoke('sohub_peers', dict(contact=contact, **invalid))['isError'])
        self.assertEqual(len(seen), 7)
        self.assertEqual(['confirm',contact,'automatic','post'],seen[0][0])
        self.assertEqual(dict(text='Choose', form=[field]),json.loads(seen[1][1]))
        self.assertEqual((['peers', contact],b'{}'),seen[2])
        self.assertEqual({'dialogue_id':grant},json.loads(seen[3][1]))
        self.assertEqual(['peer-send',contact,args['request'],args['expires_at']],seen[4][0])
        self.assertEqual({'dialogue_id':grant,'text':'One message'},json.loads(seen[4][1]))

    def test_resolution(self):
        seen = []
        args = route(message_id=str(uuid.uuid4()), resolution='handled')
        with patch.dict(bridge, run=lambda argv, body: seen.append((argv, body)) or (0, 'ok')):
            invoke('sohub_resolve', args)
            self.assertTrue(invoke('sohub_resolve', dict(args, resolution='GO'))['isError'])
        self.assertEqual(len(seen), 1)
        self.assertEqual(seen[0][0], ['resolve',args['contact'],args['request'],args['expires_at']])
        self.assertEqual(json.loads(seen[0][1]),dict(message_id=args['message_id'], resolution='handled'))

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


class QuestionCLI(unittest.TestCase):
    def test_deadlines_and_form_validation_before_publishing(self):
        now = 1800000000
        args = route()
        contact = args['contact']
        pin = [1, 2, 'thread', 3, False]

        def send(form, lifetime):
            expiry = time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime(now + lifetime))
            body = json.dumps(dict(text='Example', form=form)).encode()
            with patch.object(sys, 'stdin', io.TextIOWrapper(io.BytesIO(body))):
                return AGENT['main'](['question', contact, args['request'], expiry])

        with tempfile.TemporaryDirectory() as raw, patch.dict(os.environ, {}, clear=True), \
                patch('time.time', return_value=now), patch.object(sp, 'run') as publish:
            ledger = Path(raw)/'ledger'
            receipt = ledger.parent/('agent-'+contact+'.json')
            receipt.write_text(json.dumps(dict(client='codex', contact=contact, process=pin,
                                               guide=AGENT['GUIDE'].stat().st_mtime_ns)))
            receipt.chmod(0o600)
            publish.return_value.returncode = 0
            with patch.dict(agent, resolve=lambda: (ledger, contact, 'codex', pin)):
                self.assertEqual(send([NOTE], 300), 0)
                self.assertEqual(send([ACTION, NOTE], 86400), 0)
                self.assertEqual(publish.call_args.args[0][-1], '--question')
                self.assertEqual(json.loads(publish.call_args.kwargs['input'])['form'], [ACTION, NOTE])
                for form, seconds in [([NOTE], 301), ([ACTION], 86401), ([ACTION], 0), ([NOTE, ACTION], 60),
                                      ([dict(ACTION, options=[' Go '])], 60), ([dict(ACTION, plan={})], 60)]:
                    with self.assertRaises(ValueError):
                        send(form, seconds)
                self.assertEqual(publish.call_count, 2)

                def link(seconds):
                    expiry = time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime(now + seconds))
                    actions = dict(layout='card',items=[dict(kind='download',label='Get build',url='https://example.org/build.apk')])
                    with patch.object(sys, 'stdin', io.TextIOWrapper(io.BytesIO(json.dumps(dict(text='Build',actions=actions)).encode()))):
                        return AGENT['main'](['actions', contact, args['request'], expiry])

                self.assertEqual(link(7200), 0)
                self.assertEqual(publish.call_args.args[0][-1], '--actions')
                with self.assertRaises(ValueError):
                    link(86401)
                self.assertEqual(publish.call_count, 3)

                report = dict(text='Progress', reply=str(uuid.uuid4()), operation=dict(
                    state='running', percent=50, lot=dict(id=str(uuid.uuid4()), name='Review')))
                for lifetime in (300,301):
                    expiry = AGENT['EXCHANGE']['stamp'](now + lifetime)
                    with patch.object(sys, 'stdin', io.TextIOWrapper(io.BytesIO(json.dumps(report).encode()))):
                        command = ['operation',contact,args['request'],expiry]
                        if lifetime > 300:
                            with self.assertRaises(ValueError):
                                AGENT['main'](command)
                        else:
                            self.assertEqual(AGENT['main'](command), 0)
                self.assertEqual(publish.call_count, 4)
                self.assertEqual(publish.call_args.args[0][-1], '--operation')
                self.assertEqual(json.loads(publish.call_args.kwargs['input']), report)


class OneShot(unittest.TestCase):
    """The real server runs as a child process, beside a recording stand-in for agent.py."""

    def setUp(self):
        folder = tempfile.TemporaryDirectory()
        self.addCleanup(folder.cleanup)
        self.folder = Path(folder.name)/'dev'
        self.folder.mkdir(mode=0o700)
        remote = self.folder.parent/'remote'
        remote.mkdir()
        (remote/'exchange.py').write_bytes((DEV.parent/'remote/exchange.py').read_bytes())
        self.server = self.folder/'sohub-mcp.py'
        self.server.write_bytes((DEV/'sohub-mcp.py').read_bytes())
        self.log = self.folder/'calls'
        (self.folder/'agent.py').write_text(
            'import json, sys\nfrom pathlib import Path\n'
            'body = sys.stdin.buffer.read().decode()\n'
            'with Path(__file__).with_name("calls").open("a") as out:\n'
            '    out.write(json.dumps([sys.argv[1:], body])+"\\n")\n'
            'if "deny" in body: sys.exit("Channel unconfirmed.")\n'
            'print("Accepted é.")\n')

    def input(self, data, mode=0o600):
        path = self.folder/(str(uuid.uuid4())+'.json')
        path.write_text(data if isinstance(data, str) else json.dumps(data))
        path.chmod(mode)
        return path

    def run_call(self, path):
        return BRIDGE['oneshot'](str(path), self.server)

    def calls(self):
        return [json.loads(line) for line in self.log.read_text().splitlines()] if self.log.exists() else []

    def test_success_for_each_tool_kind(self):
        args = route()
        contact, grant = args['contact'], str(uuid.uuid4())
        plan = dict(key='K', version=1, title='T', duration='1 h', progress='0',
                    lots=[dict(name='A', result='B', duration='1 h')])
        field = dict(id='where', label='Where?', kind='text', required=True)
        requests = (('sohub_status', {}), ('sohub_post', dict(args, message='Été')), ('sohub_plan', dict(args, plan=plan)),
                    ('sohub_question', dict(args, message='Choose', form=[field])),
                    ('sohub_peers', dict(contact=contact)),
                    ('sohub_peer_send', dict(args, dialogue_id=grant, text='One')))
        for name, arguments in requests:
            expected = 'Accepted é.'
            if name == 'sohub_status':
                expected += '\n' + BRIDGE['activity_status']()
            self.assertEqual((0, expected), self.run_call(self.input(dict(tool=name, arguments=arguments))), name)
        self.assertEqual(['status', 'post', 'plan', 'question', 'peers', 'peer-send'],
                         [argv[1] for argv, _ in self.calls()])
        self.assertEqual(['--mcp', 'post', contact, args['request'], args['expires_at']], self.calls()[1][0])
        self.assertEqual('Été', self.calls()[1][1])

    def test_preview_through_one_shot_and_agent(self):
        # Exercise the actual CLI, MCP server and agent up to the PHP publication boundary.
        # Replace only the foreground binding and the publisher with local fixtures.
        contact, parent = str(uuid.uuid4()), str(uuid.uuid4())
        (self.folder/'agent.py').write_text(
            'import os, runpy, sys\nfrom pathlib import Path\nfrom unittest.mock import patch\n'
            f'main = runpy.run_path({str(DEV/"agent.py")!r})["main"]\n'
            'os.umask(0o077)\nos.environ.pop("SOHUB_REMOTE_LEDGER", None)\n'
            'base = Path(__file__).parent\n'
            f'binding = (base/"ledger", {contact!r}, "codex", [1,2,"fixture",3,False])\n'
            'with patch.dict(main.__globals__, resolve=lambda:binding, MCP=True), patch("subprocess.run") as send:\n'
            '    send.return_value.returncode = 0\n'
            '    assert sys.argv[1] == "--mcp"\n'
            '    code = main(sys.argv[2:])\n'
            '    if send.called:\n'
            '        send.assert_called_once()\n'
            '        assert send.call_args.args[0][-1] == "--question"\n'
            '        with (base/"calls").open("ab") as log:\n'
            '            log.write(send.call_args.kwargs["input"] + b"\\n")\n'
            '    sys.exit(code)\n')

        def cli(tool, **arguments):
            path = self.input(dict(tool=tool, arguments=dict(contact=contact, **arguments)))
            return sp.run([sys.executable, '-IB', self.server, 'call', path], capture_output=True, timeout=10)

        self.assertEqual(cli('sohub_route', final='automatic').returncode, 0)
        plan = dict(key='Read', version=1, title='Example', duration='1 h', progress='0',
                    lots=[dict(name='A', result='B', duration='1 h')], preview='À vérifier',
                    schedule_unavailable=dict(time='23:00', reason='No local wake'))
        expiry = time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime(time.time()+600))
        def submit(card):
            return cli('sohub_plan', reply=parent, request=str(uuid.uuid4()), expires_at=expiry, plan=card)

        for hour in ('23', '25:01', '00:60', '00:00\n'):
            self.assertEqual(submit(dict(plan, schedule_unavailable=dict(time=hour, reason='No'))).returncode, 1)
        self.assertEqual(submit({k: v for k, v in plan.items() if k != 'preview'}).returncode, 1)
        published = submit(plan)
        self.assertEqual(published.returncode, 0, published.stderr)
        self.assertIn(b'Read-only preview', published.stdout)
        self.assertIn(parent.encode(), published.stdout)
        for reason in ('', ' ', 'a\nb', '\u202e', 'é'*241, True, None):
            self.assertEqual(submit(dict(plan, preview=reason)).returncode, 1)
        card, = self.calls()
        self.assertEqual(card['form'][0]['plan'], plan)
        self.assertEqual(card['reply'], parent)
        self.assertFalse(card['caption'])
        self.assertIn(plan['preview'], card['text'])

    def test_text_only_client_refuses_photo_before_starting_server(self):
        args = {key:str(uuid.uuid4()) for key in ('contact', 'reply', 'image_id')}
        with patch('subprocess.Popen', side_effect=AssertionError('No server expected')):
            code, output = self.run_call(self.input(dict(tool='sohub_photo', arguments=args)))
        self.assertEqual(2, code)
        self.assertIn('text-only', output)
        self.assertEqual([], self.calls())

    def test_server_denial_is_not_retried(self):
        code, output = self.run_call(self.input(dict(tool='sohub_post', arguments=route(message='deny'))))
        self.assertEqual((1, 'Channel unconfirmed.'), (code, output))
        self.assertEqual(1, len(self.calls()))

    def test_custom_response(self):
        def send(form):
            return self.run_call(self.input(dict(tool='sohub_question', arguments=route(message='Example', form=form))))
        self.assertEqual(send([ACTION, NOTE])[0], 0)
        self.assertEqual(send([dict(ACTION, options=['go'])])[0], 1)
        self.assertEqual(send([dict(ACTION, action=dict(key='os-release', version=True))])[0], 1)
        (argv, body), = self.calls()
        self.assertEqual(argv[:2], ['--mcp', 'question'])
        self.assertEqual(json.loads(body), dict(text='Example', form=[ACTION, NOTE]))

    def test_ambiguous_request_never_dispatched(self):
        for text in ('{"tool":"sohub_post","tool":"sohub_status","arguments":{}}',
                     '{"tool":"sohub_route","arguments":{"contact":"a","contact":"b"}}'):
            self.assertEqual(2, self.run_call(self.input(text))[0])
        self.assertEqual([], self.calls())
        contact = str(uuid.uuid4())
        for mode, status in (('invalid', 1), ('post', 0)):
            self.assertEqual(status, self.run_call(self.input(dict(tool='sohub_route',
                             arguments=dict(contact=contact, final=mode))))[0])
        self.assertEqual([(['--mcp','confirm',contact,'post','post'], '')], [tuple(row) for row in self.calls()])

    def test_refused_without_adapter_call(self):
        valid = dict(tool='sohub_status', arguments={})
        link, hard = self.folder/'link.json', self.folder/'hard.json'
        link.symlink_to(self.input(valid))
        os.link(self.input(valid), hard)
        fifo = self.folder/'fifo.json'
        os.mkfifo(fifo, 0o600)
        for path in (self.input(valid, 0o644), self.input(valid, 0o620), link, hard, fifo, self.folder,
                     self.folder/'missing.json', self.input('secret-value'), self.input([]),
                     self.input(dict(valid, extra=1)), self.input(dict(valid, tool='sohub_confirm')),
                     self.input(' '*BRIDGE['LINE'])):
            code, output = self.run_call(path)
            self.assertEqual(2, code, path)
            self.assertNotIn('secret-value', output)
        self.assertEqual(1, self.run_call(self.input(dict(valid, arguments={'extra': 'x'})))[0])
        shared = self.input(valid)
        self.folder.chmod(0o777)
        self.assertEqual(2, self.run_call(shared)[0])
        self.folder.chmod(0o700)
        self.assertEqual([], self.calls())

    def test_server_failure(self):
        path = self.input(dict(tool='sohub_status', arguments={}))
        self.server.write_text('')
        self.assertEqual((3, 'MCP server unavailable, nothing sent.'), self.run_call(path))

    def test_lost_answer_is_unknown(self):
        # The server leaves after discovery, while the call is pending.
        source = self.server.read_text().replace("answer = call(name, params.get('arguments', {}))", 'os._exit(1)')
        self.server.write_text(source)
        code, output = self.run_call(self.input(dict(tool='sohub_status', arguments={})))
        self.assertEqual(3, code)
        self.assertIn('Outcome unknown', output)

    def test_command_line(self):
        path = self.input(dict(tool='sohub_status', arguments={}))
        done = sp.run([sys.executable, '-IB', str(self.server), 'call', str(path)], capture_output=True,
                      stdin=sp.DEVNULL, timeout=30)
        self.assertEqual((0, b''), (done.returncode, done.stderr))
        self.assertTrue(done.stdout.decode().startswith('Accepted é.\n'))
        self.assertIn(b'sohub_post.operation: state, title, label, percent, lot', done.stdout)
        done = sp.run([sys.executable, '-IB', str(self.server), 'other'], capture_output=True, timeout=30)
        self.assertEqual(2, done.returncode)


def confirm_private_route(server, contact):
    """Serve the private progress read before the first message or photo request."""
    def progress():
        with server.accept()[0] as channel:
            channel.settimeout(4)
            with channel.makefile('rb') as stream:
                query = json.loads(stream.readline())
            channel.sendall(b'{"actions":[],"items":[],"work":null}\n')
            return query

    # These tests call main directly. Match the private file mode of the CLI.
    previous = os.umask(0o077)
    try:
        with ThreadPoolExecutor(max_workers=1) as pool:
            query = pool.submit(progress)
            result = invoke('sohub_route', dict(contact=contact))
            if query.result() != dict(contact=contact, task='tasks', arguments={'work': True}):
                raise AssertionError('Expected a private progress read during route confirmation')
            return result
    finally:
        os.umask(previous)


class TerminalAnswer(unittest.TestCase):
    def test_scoped_first_page_and_legacy_reader(self):
        contact, question, message = (str(uuid.uuid4()) for _ in range(3))
        values = [dict(id='colors',values=['blue','red']),dict(id='note',values=['🟢'*1900+'\n\t"yes"'])]
        row = dict(id=message, text='x'*4096, images=[])
        head = dict(row, answers=values, in_reply_to=question, reply_context=dict(id=question, excerpt='Pick'))
        args = dict(contact=contact, message_id=message)
        expected = dict(id=message, in_reply_to=question, answers=values)
        requests, acks = [], []

        def relay():
            # Empty first read simulates an older publisher that does not know the selector.
            for page,item in [(1,head),(1,head),(2,row),(1,dict(head,id=question)),(1,dict(head,answers=values*2)),
                              (1,dict(head,path='/private')),(1,dict(head,reply_context=dict(id=message))),
                              (1,None),(1,None),(1,row)]:
                with server.accept()[0] as channel:
                    channel.settimeout(4)
                    with channel.makefile('rb') as stream:
                        requests.append(json.loads(stream.readline()))
                        if item:
                            reply = dict(id=message,page=page,pages=2,messages=[item])
                            channel.sendall(json.dumps(reply, ensure_ascii=False).encode()+b'\n')
                            acks.append(stream.readline())

        def run(argv, body):
            self.assertFalse(body)
            with redirect_stdout(io.StringIO()) as out:
                try:
                    return AGENT['main'](argv), out.getvalue()
                except (ValueError,OSError):
                    self.assertFalse(out.getvalue())
                    return 1, ''

        with tempfile.TemporaryDirectory() as work, socket.socket(socket.AF_UNIX) as server:
            ledger = Path(work)/'l'
            ledger.mkdir(mode=0o700)
            binding = (ledger, contact, 'codex', (1,2,3,4,False,os.getpid()))
            endpoint = ledger/(contact+'.sock')
            server.bind(str(endpoint))
            endpoint.chmod(0o600)
            server.listen()
            server.settimeout(4)
            with patch.dict(agent, MCP=True, resolve=lambda:binding), patch.dict(bridge,run=run), \
                    patch.dict(os.environ,{},clear=True):
                self.assertTrue(invoke('sohub_message',args)['isError'])
                self.assertFalse(confirm_private_route(server, contact)['isError'])
                (ledger.parent/('agent-'+contact+'.json')).chmod(0o600)
                worker = Thread(target=relay)
                worker.start()
                for _ in range(2):
                    self.assertEqual(invoke('sohub_message',args)['structuredContent'], expected)
                tail = invoke('sohub_message',dict(args,page=2))
                self.assertFalse(tail['isError'])
                self.assertNotIn('structuredContent',tail)
                for _ in range(4):
                    refused = invoke('sohub_message',args)
                    self.assertTrue(refused['isError'])
                    self.assertNotIn('structuredContent',refused)
                    self.assertNotIn('/private',str(refused))
                legacy = invoke('sohub_message',args)
                self.assertFalse(legacy['isError'])
                self.assertNotIn('structuredContent',legacy)
                self.assertEqual(json.loads(legacy['content'][0]['text'])['messages'],[row])
                worker.join(timeout=5)
        self.assertEqual([request.get('structured') for request in requests], [True,True,None]+[True]*6+[None])
        self.assertEqual([request.get('references') for request in requests], [True]*8+[None,None])
        first = (message+'/1\n').encode()
        self.assertEqual(acks,[first,first,(message+'/2\n').encode(),b'',b'',b'',b'',first])


class TerminalPhoto(unittest.TestCase):
    def setUp(self):
        directory = tempfile.TemporaryDirectory(prefix='sh-')
        self.addCleanup(directory.cleanup)
        self.root = Path(directory.name)
        self.args = {key:str(uuid.uuid4()) for key in ('contact', 'reply', 'image_id')}
        self.body = b'\x89PNG\r\n\x1a\nphoto'
        self.path = self.root/'private.png'
        self.path.write_bytes(self.body)
        self.path.chmod(0o600)
        self.reply = dict(id=self.args['reply'], image_id=self.args['image_id'], path=str(self.path),
                          digest=hashlib.sha256(self.body).hexdigest())

    def test_saved_screen_request(self):
        image, contact = self.args['image_id'], self.args['contact']
        data = base64.b64encode(self.body).decode()
        listing = [dict(id=image, at=1765700000000)]
        calls = []
        def dispatch(args, body):
            operation, target, request_id, selector = args
            self.assertEqual((operation, target, body), ('captures', contact, b''))
            self.assertNotIn(uuid.UUID(request_id), calls)
            calls.append(uuid.UUID(request_id))
            if selector == 'list':
                return 0, json.dumps(dict(items=listing))
            self.assertEqual(image, selector)
            return 0, json.dumps(dict(mimeType='image/png', data=data))
        call = lambda **fields: invoke('sohub_captures', dict(contact=contact, **fields))
        with patch.dict(bridge, run=dispatch):
            self.assertEqual(json.loads(call()['content'][0]['text'])['items'], listing)
            self.assertEqual(call(image_id=image)['content'][0]['data'], data)
            self.assertTrue(call(image_id='invalid')['isError'])
            self.assertTrue(call(path=str(self.path))['isError'])
        with patch.dict(bridge, run=lambda *_: (1, str(self.path))):
            result = call(image_id=image)
            self.assertTrue(result['isError'])
            self.assertNotIn(str(self.path), str(result))

    def test_selectors_and_unavailable_adapter(self):
        with patch.dict(bridge, run=lambda *_: self.fail('Unexpected dispatch')):
            for change in (dict(contact=''), dict(reply='quoted'), dict(image_id=str(self.path)),
                           dict(path=str(self.path)), dict(page=1)):
                self.assertTrue(invoke('sohub_photo', dict(self.args, **change))['isError'])
        with patch.dict(bridge, run=lambda *_: (_ for _ in ()).throw(sp.TimeoutExpired('agent', 1))):
            self.assertTrue(invoke('sohub_photo', self.args)['isError'])
        for code, output in [(1, str(self.path)), (0, json.dumps(self.reply)), (0, 'not JSON'),
                             (0, json.dumps(dict(mimeType='image/png', data='invalid')))]:
            with patch.dict(bridge, run=lambda *_: (code, output)):
                response = invoke('sohub_photo', self.args)
                self.assertTrue(response['isError'])
                self.assertNotIn(str(self.path), str(response))

    def test_bound_file(self):
        direct = dict(id=self.args['reply'], image_id=self.args['image_id'], extension='png',
                      data=base64.b64encode(self.body).decode(), digest=hashlib.sha256(self.body).hexdigest())
        self.assertEqual(json.loads(AGENT['photo_content'](direct, direct['id'], direct['image_id']))['data'],
                         direct['data'])
        with self.assertRaises(ValueError):
            AGENT['photo_content'](dict(direct, digest='a'*64), direct['id'], direct['image_id'])

        def read(**changes):
            return AGENT['photo_content'](dict(self.reply, **changes), self.args['reply'], self.args['image_id'])

        for change in (dict(id=self.args['contact']), dict(image_id=self.args['reply']), dict(path='relative.png'),
                       dict(digest='0'*64), dict(extra=True)):
            with self.assertRaises(ValueError):
                read(**change)
        with patch('os.getuid', return_value=os.getuid()+1), self.assertRaises(ValueError):
            read()
        unsupported = self.root/'private.dat'
        unsupported.write_bytes(self.body)
        unsupported.chmod(0o600)
        with self.assertRaises(ValueError):
            read(path=str(unsupported))
        self.path.chmod(0o644)
        with self.assertRaises(ValueError):
            read()
        self.path.chmod(0o600)
        link = self.root/'link.png'
        link.symlink_to(self.path)
        with self.assertRaises((ValueError, OSError)):
            read(path=str(link))
        fifo = self.root/'pipe.png'
        os.mkfifo(fifo, 0o600)
        with self.assertRaises(ValueError):
            read(path=str(fifo))
        with self.path.open('wb') as file:
            file.truncate(8388609)
        with self.assertRaises(ValueError):
            read(digest=hashlib.sha256(bytes(8388609)).hexdigest())

    def test_image_only_and_type_substitution(self):
        for suffix, media, body in [('png', 'image/png', self.body), ('jpg', 'image/jpeg', b'\xff\xd8\xffx'),
                                    ('jpeg', 'image/jpeg', b'\xff\xd8\xffy'), ('webp', 'image/webp', b'RIFF1234WEBP')]:
            path = self.root/('test.'+suffix)
            path.write_bytes(body)
            path.chmod(0o600)
            answer = dict(self.reply, path=str(path), digest=hashlib.sha256(body).hexdigest())
            output = AGENT['photo_content'](answer, self.args['reply'], self.args['image_id'])
            self.assertEqual(BRIDGE['photo_result'](output), dict(isError=False, content=[
                dict(type='image', mimeType=media, data=base64.b64encode(body).decode())]))
            wrong = dict(json.loads(output), mimeType='image/jpeg' if suffix == 'png' else 'image/png')
            self.assertTrue(BRIDGE['photo_result'](json.dumps(wrong))['isError'])

    def test_pinned_socket_and_replacement_before_release(self):
        contact = self.args['contact']
        ledger = self.root/'l'
        ledger.mkdir(mode=0o700)
        pid = os.getpid()
        binding = (ledger, contact, 'codex', (1, 2, 3, 4, False, pid))
        calls, acknowledgements = [], []
        server = socket.socket(socket.AF_UNIX)
        self.addCleanup(server.close)
        endpoint = ledger/(contact+'.sock')
        server.bind(str(endpoint))
        endpoint.chmod(0o600)
        server.listen()
        server.settimeout(4)

        def relay():
            reply = json.dumps(self.reply)
            for response in (reply, reply, json.dumps(dict(self.reply, image_id=contact)),
                             '{"path":"/wrong.png",'+reply[1:]):
                with server.accept()[0] as channel:
                    channel.settimeout(4)
                    with channel.makefile('rb') as stream:
                        calls.append(json.loads(stream.readline()))
                    channel.sendall(response.encode()+b'\n')
                    acknowledgements.append(channel.recv(1))

        def run(argv, body):
            self.assertEqual(body, b'')
            with redirect_stdout(io.StringIO()) as out:
                try:
                    return AGENT['main'](argv), out.getvalue()
                except (ValueError, OSError):
                    self.assertFalse(out.getvalue())
                    return 1, str(self.path)

        with patch.dict(agent, MCP=True, resolve=lambda:binding), patch.dict(bridge, run=run), \
                patch.dict(os.environ, {}, clear=True):
            self.assertTrue(invoke('sohub_photo', self.args)['isError'])
            self.assertFalse(confirm_private_route(server, contact)['isError'])
            (self.root/('agent-'+contact+'.json')).chmod(0o600)
            self.assertTrue(invoke('sohub_photo', dict(self.args, contact=self.args['reply']))['isError'])
            with patch.dict(agent, MCP=False):
                self.assertTrue(invoke('sohub_photo', self.args)['isError'])
            worker = Thread(target=relay)
            worker.start()
            answer = invoke('sohub_photo', self.args)
            self.assertEqual(answer, dict(isError=False, content=[
                dict(type='image', mimeType='image/png', data=base64.b64encode(self.body).decode())]))
            pins = iter([binding, binding, None])
            with patch.dict(agent, resolve=lambda: next(pins)):
                self.assertTrue(invoke('sohub_photo', self.args)['isError'])
            self.assertTrue(invoke('sohub_photo', self.args)['isError'])
            self.assertTrue(invoke('sohub_photo', self.args)['isError'])
            worker.join(timeout=5)
        expected = dict(contact=contact, process=[pid, agent['LINKS']['proc'](pid)[21]],
                        message_id=self.args['reply'], image_id=self.args['image_id'])
        self.assertEqual(calls, [expected]*4)
        self.assertEqual(acknowledgements, [b'']*4)


class ReactionSocket(unittest.TestCase):
    def setUp(self):
        self.message, self.contact = (str(uuid.uuid4()) for _ in range(2))
        self.read = dict(message_id=self.message)
        self.body = dict(self.read, emojis=['👩🏽‍💻','❤️','🏳️‍🌈','1️⃣','🇫🇷'], comment='  Très bien 👩🏽‍💻  ')
        self.update = dict(self.body, request=str(uuid.uuid4()), expected_revision=0,
                           expires_at=AGENT['EXCHANGE']['stamp'](time.time()+100))

    def test_before_dispatch(self):
        with patch.dict(bridge, run=lambda *_: self.fail('Unexpected dispatch')):
            for change in (dict(emojis=['x']), dict(emojis=['👀👀']), dict(emojis=['👏']*2), dict(emojis=[[]]),
                           dict(emojis=[]), dict(comment=' '), dict(comment='bad\u2028line'), dict(comment='a\nb'),
                           dict(comment='😀'*121), dict(expected_revision=False), dict(expected_revision=-1),
                           dict(message_id='other'), dict(request='other'), dict(expires_at='2030-01-01T00:00:00Z'),
                           dict(expires_at='2000-01-01T00:00:00Z'), dict(reply=self.message), dict(target='phone')):
                args = dict(self.update, contact=self.contact, **change)
                self.assertTrue(invoke('sohub_react', args)['isError'])
            self.assertTrue(invoke('sohub_reactions', dict(self.update, contact=self.contact))['isError'])
        with patch.dict(bridge, run=lambda *_: (_ for _ in ()).throw(sp.TimeoutExpired('agent', 1))):
            unknown = invoke('sohub_react', dict(self.update, contact=self.contact))
            self.assertTrue(unknown['isError'])
            self.assertIn('Do not replay', str(unknown))

    def test_bound_session(self):
        other = dict(mine=False, revision=2, emojis=['🤝'], comment='a'*120)
        mine = dict(mine=True, revision=1, emojis=self.body['emojis'], comment=self.body['comment'])
        before = dict(id=self.message, reactions=[other])
        after = dict(id=self.message, reactions=[other,mine])
        calls = []
        with tempfile.TemporaryDirectory(prefix='sh-') as name, socket.socket(socket.AF_UNIX) as server:
            folder = Path(name)
            ledger = folder/'l'
            ledger.mkdir(mode=0o700)
            binding = (ledger,self.contact,'codex',(1,2,3,4,False,6))
            server.bind(str(ledger/(self.contact+'.sock')))
            server.settimeout(4)
            server.listen()

            def relay():
                for response in [before, after, dict(after, id=self.contact), None]:
                    with server.accept()[0] as channel:
                        channel.settimeout(4)
                        calls.append(json.loads(channel.makefile('rb').readline()))
                        if response:
                            channel.sendall(json.dumps(response).encode()+b'\n')

            def run(argv, body):
                output = io.StringIO()
                with patch.object(sys, 'stdin', io.TextIOWrapper(io.BytesIO(body))), redirect_stdout(output):
                    try:
                        return agent['main'](argv), output.getvalue().strip()
                    except (ValueError, OSError):
                        return 1, ''

            worker = Thread(target=relay)
            worker.start()
            with patch.dict(agent, resolve=lambda:binding), patch.dict(bridge, run=run), patch.dict(os.environ,{},clear=True):
                read = dict(contact=self.contact, **self.read)
                write = dict(contact=self.contact, **self.update)
                self.assertTrue(invoke('sohub_reactions', read)['isError'])
                with redirect_stdout(io.StringIO()):
                    agent['main'](['confirm', self.contact,'automatic','post'])
                self.assertTrue(invoke('sohub_react', dict(write,contact=self.message))['isError'])
                for tool,args,response in [('sohub_reactions',read,before), ('sohub_react',write,after)]:
                    result = invoke(tool,args)
                    self.assertFalse(result['isError'])
                    self.assertEqual(json.loads(result['content'][0]['text']), response)
                self.assertTrue(invoke('sohub_reactions',read)['isError'])
                self.assertTrue(invoke('sohub_react',write)['isError'])
            worker.join(timeout=5)
        intent = dict(request_id=self.update['request'], expires_at=self.update['expires_at'],
                      expected_revision=0, input=self.body)
        self.assertEqual(calls, [dict(contact=self.contact, reaction='reactions', arguments=self.read),
                                 dict(contact=self.contact, reaction='react', arguments=intent)]*2)


class PeerSocket(unittest.TestCase):
    def test_scoped_wire(self):
        contact, grant, request_id, message = [str(uuid.uuid4()) for _ in range(4)]
        expires = '2030-01-01T12:00:00Z'
        payload = {'dialogue_id':grant, 'text':'Explicit question'}
        peer = str(uuid.uuid4())
        entry = dict(id=message, source_id=peer, text='é', text_bytes=2, created_at='2030-01-01T11:00:00Z')
        page = dict(items=[dict(id=grant, peer_id=peer, name='Alex 👩‍💻')], messages=[entry])
        exact = dict(dialogue_id=grant, message_id=message)
        with tempfile.TemporaryDirectory(prefix='sh-') as name, socket.socket(socket.AF_UNIX) as server:
            folder = Path(name)
            server.bind(str(folder/(contact+'.sock')))
            (folder/(contact+'.sock')).chmod(0o600)
            binding = (folder, contact, 'codex', (1, 2, 3, 4, False, os.getpid()))
            receipt = folder/('agent-'+contact+'.json')
            receipt.write_text(json.dumps(dict(client='codex', contact=contact, process=binding[3],
                                               guide=agent['GUIDE'].stat().st_mtime_ns)))
            receipt.chmod(0o600)
            server.settimeout(4)
            server.listen()
            calls = []
            def relay():
                for line in (json.dumps(dict(page,messages=[])).encode()+b'\n', json.dumps({'id':message}).encode()+b'\n',
                             b'wait 5\n', b'stop\n', json.dumps(page).encode()+b'\n',
                             json.dumps(dict(page,has_more=True)).encode()+b'\n',
                             json.dumps(dict(page,messages=[dict(entry,text_bytes=10)])).encode()+b'\n',
                             json.dumps(page).encode()+b'\n'):
                    with server.accept()[0] as channel:
                        channel.settimeout(4)
                        with channel.makefile('rb') as conn:
                            calls.append(json.loads(conn.readline()))
                        channel.sendall(line)
            worker = Thread(target=relay)
            worker.start()
            def read(query):
                source = io.TextIOWrapper(io.BytesIO(json.dumps(query).encode()))
                with patch.object(sys, 'stdin', source):
                    return AGENT['main'](['peers', contact])
            output, errors = io.StringIO(), io.StringIO()
            with redirect_stdout(output), redirect_stderr(errors), patch.dict(agent, MCP=True, resolve=lambda:binding), \
                    patch.dict(os.environ, {'SOHUB_REMOTE_LEDGER':name}):
                self.assertEqual(read({}),0)
                self.assertEqual(AGENT['dialogue'](folder,contact,payload,request_id,expires),0)
                self.assertEqual(read({}),3)
                self.assertEqual(read({}),3)
                self.assertEqual(read(exact),0)
                self.assertEqual(read(dict(dialogue_id=grant)),0)
                rows = [json.loads(row) for row in output.getvalue().splitlines()]
                self.assertEqual(rows[0],dict(page,messages=[]))
                self.assertEqual(rows[2],page)
                before = output.getvalue()
                with self.assertRaises(ValueError):
                    read(exact)
                changed = (*binding[:3], (*binding[3][:-1], os.getpid()+1))
                pins = iter((binding, binding, changed))
                with patch.dict(agent, resolve=lambda:next(pins)), self.assertRaises(ValueError):
                    read(exact)
                self.assertEqual(output.getvalue(),before)
                with self.assertRaises(ValueError):
                    AGENT['dialogue'](folder,contact,dict(payload, target=contact),request_id,expires)
            worker.join(timeout=5)
            self.assertEqual(calls[0],dict(contact=contact, peer='list', arguments={}))
            self.assertEqual(calls[1],dict(contact=contact, peer='send',
                arguments=dict(request_id=request_id,expires_at=expires,input=payload)))
            self.assertEqual(len(calls),8)
            self.assertEqual(calls[4],dict(contact=contact,peer='list',arguments=exact))
            self.assertEqual(calls[5]['arguments'],dict(dialogue_id=grant,paged=True))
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


    def test_codex_keeps_thread_last_and_limits_approvals(self):
        thread = str(uuid.uuid4())
        # A registered server in the real profile points at the primary
        # checkout. The default launcher fixture runs in an isolated clone.
        with tempfile.TemporaryDirectory() as home, patch.dict(os.environ, CODEX_HOME=home):
            command = ADP['codex_command'](thread)
        self.assertEqual(['codex', 'resume'], command[:2])
        self.assertEqual(thread, command[-1])
        self.assertIn('mcp_servers.sohub_session.args='+json.dumps(['-IB', str(DEV/'sohub-mcp.py')]), command)
        prefix = 'mcp_servers.sohub_session.'
        approved = runpy.run_path(str(DEV/'mcp-policy.py'))['APPROVED']
        self.assertEqual([prefix+'tools.'+name+'.approval_mode="approve"' for name in approved],
                         [item for item in command if 'approval' in item or 'bypass' in item])
        self.assertFalse(any('disabled_tools' in item or 'enabled_tools' in item for item in command))

    def test_claude_adds_one_server(self):
        option, value = ADP['claude_mcp']()
        self.assertEqual('--mcp-config', option)
        self.assertEqual(sys.executable, json.loads(value)['mcpServers']['sohub-session']['command'])
        thread = str(uuid.uuid4())
        with tempfile.TemporaryDirectory() as home, patch.dict(os.environ, CLAUDE_CONFIG_DIR=home), \
                patch.dict(ADP['claude_terminal'].__globals__, claude_options=lambda *_: []), patch('shutil.which', return_value='/opt/claude'):
            command = ADP['claude_terminal'](Path('/tmp'), thread)
        self.assertNotIn('tmux', command)
        self.assertEqual(command[:2], ['env','CLAUDE_CODE_DISABLE_ALTERNATE_SCREEN=1'])
        start = command.index('/opt/claude')
        self.assertEqual([option, value, '--resume', thread], command[start+1:start+5])
        approved = runpy.run_path(str(DEV/'mcp-policy.py'))['APPROVED']
        self.assertEqual(['--allowedTools', *['mcp__sohub-session__'+key for key in approved],
                          *ADP['WINDOW']],command[command.index('--allowedTools'):])
        self.assertFalse(any('skip-permissions' in item or 'permission-mode' in item for item in command))

    def test_unreviewed_tools_keep_normal_permissions(self):
        policy = runpy.run_path(str(DEV/'mcp-policy.py'))
        with patch.object(Path, 'read_text', return_value="TOOLS = {'extra': None}"):
            for client in ('claude','codex'):
                with self.assertRaises(ValueError):
                    policy['launch_options'](client)
                with redirect_stderr(io.StringIO()):
                    self.assertEqual([],ADP['mcp_permissions'](client))

    def test_redirected_policy_or_bridge_keeps_normal_permissions(self):
        permissions = ADP['mcp_permissions']
        with tempfile.TemporaryDirectory() as name, patch.dict(permissions.__globals__, ROOT=Path(name)):
            dev = Path(name)/'scripts/dev'
            dev.mkdir(parents=True)
            (dev/'mcp-policy.py').symlink_to(DEV/'mcp-policy.py')
            with redirect_stderr(io.StringIO()):
                self.assertEqual([],permissions('claude'))
            (dev/'mcp-policy.py').unlink()
            (dev/'mcp-policy.py').write_bytes((DEV/'mcp-policy.py').read_bytes())
            (dev/'sohub-mcp.py').symlink_to(DEV/'sohub-mcp.py')
            with redirect_stderr(io.StringIO()):
                self.assertEqual([],permissions('codex'))


if __name__ == '__main__':
    os.umask(0o077)
    unittest.main()
