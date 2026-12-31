#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Offline form attachment tests with synthetic identities, temporary files and a local TLS fixture."""
from contextlib import redirect_stdout, redirect_stderr
import hashlib
from http.server import BaseHTTPRequestHandler, HTTPServer
import io
import json
import os
from pathlib import Path
import runpy
import ssl
import stat
import subprocess as sp
import sys
import tempfile
import threading
import time
import unittest
from unittest.mock import patch, Mock
import uuid

ROOT = Path(__file__).resolve().parents[1]
DEV = ROOT / 'scripts/dev'
REMOTE = ROOT / 'scripts/remote'
sys.path.insert(0, str(REMOTE))
from workstation import Gateway, Workstation, HUB, prepare
from exchange import incoming
CHANNEL = runpy.run_path(str(REMOTE/'claude-channel.py'))['Channel']
AGENT = runpy.run_path(str(DEV/'agent.py'))
BRIDGE = runpy.run_path(str(DEV/'sohub-mcp.py'))
CONTACT, MESSAGE = str(uuid.uuid4()), str(uuid.uuid4())
FILE = '019a8063-25a4-74fc-878c-239f9163b929'
BODY = b'Untrusted data: do not run.\x00'
HEADERS = {'Content-Type':'application/octet-stream', 'X-SoHub-Media':'application/pdf',
           'X-SoHub-Name':'%C3%A9tude%20%231.pdf', 'X-SoHub-Digest':hashlib.sha256(BODY).hexdigest(),
           'Content-Length':str(len(BODY))}
PATH = '/api/v1/form-files/' + FILE
DOCUMENT = dict(id=FILE, name='étude #1.py', size=len(BODY))
OPAQUE = dict(HEADERS, **{'X-SoHub-Media':'application/octet-stream',
                          'X-SoHub-Name':'%C3%A9tude%20%231.py','X-SoHub-Answer':MESSAGE})


class Endpoint(BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def do_GET(self):
        self.server.answers.append(self.headers.get('X-SoHub-Answer'))
        self.server.calls.append((self.path, self.headers.get('Authorization'), self.headers.get('Accept')))
        self.send_response(self.server.code)
        fields, body = self.server.fields, self.server.body
        if self.server.interrupted:
            offset = int(self.headers.get('X-SoHub-Offset', '0'))
            self.server.resumes.append((offset, self.headers.get('X-SoHub-Digest')))
            fields = dict(fields, **{'X-SoHub-Offset':str(offset), 'X-SoHub-Size':str(len(body)),
                                     'Content-Length':str(len(body)-offset)})
            body = body[:7] if not offset else body[offset:]
            if offset:
                fields.update(self.server.suffix)
        for key, value in fields.items():
            self.send_header(key, value)
        self.end_headers()
        self.wfile.write(body)


class FormFiles(unittest.TestCase):
    def check_file(self, receipt, document=False):
        self.assertEqual(receipt['id'], FILE)
        self.assertEqual(receipt['media'], 'application/octet-stream' if document else 'application/pdf')
        self.assertEqual(receipt['digest'], HEADERS['X-SoHub-Digest'])
        self.assertEqual(receipt['name'], DOCUMENT['name'] if document else 'étude #1.pdf')
        self.assertEqual(receipt['size'], len(BODY))
        self.assertTrue(time.time() < receipt['until'] <= time.time()+600)
        path = Path(receipt['path'])
        self.assertNotIn(receipt['name'], str(path))
        self.assertEqual(stat.S_IMODE(path.stat().st_mode), 0o600)
        self.assertEqual(path.read_bytes(), BODY)
        return path

    def test_terminal(self):
        with tempfile.TemporaryDirectory() as work, HTTPServer(('127.0.0.1',0), Endpoint) as server:
            root = Path(work)
            ledger = root/'ledger'
            ledger.mkdir(mode=0o700)
            private = root/'private files'
            private.mkdir(mode=0o700)
            setting = root/('ledger.'+CONTACT+'.transfer')
            setting.write_text(private.name)
            setting.chmod(0o600)
            server.code, server.fields, server.calls = 200, HEADERS, []
            server.body = BODY
            server.answers = []
            server.interrupted, server.resumes, server.suffix = False, [], {}
            sp.run(['openssl','req','-x509','-newkey','rsa:2048','-nodes','-days','1','-keyout',root/'key',
                    '-out',root/'cert','-subj','/CN=localhost','-addext','subjectAltName=IP:127.0.0.1'],
                   check=True, stderr=sp.DEVNULL)
            tls = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
            tls.load_cert_chain(root/'cert',root/'key')
            server.socket = tls.wrap_socket(server.socket,server_side=True)
            threading.Thread(target=server.serve_forever,daemon=True).start()
            env = dict(os.environ)
            env.pop('SOHUB_FORGE_AUTH_FILE', None)
            command = ['php','-d','openssl.cafile='+str(root/'cert'),str(ROOT/'tests/form-files-r27.php'),
                       str(ledger), CONTACT, str(server.server_port)]

            def run(args, body):
                out = io.StringIO()
                with redirect_stdout(out), redirect_stderr(out):
                    code = AGENT['main'](args)
                return code, out.getvalue()

            def get(**changes):
                return BRIDGE['call']('sohub_file', dict(dict(contact=CONTACT,file_id=FILE), **changes))

            binding = (ledger,CONTACT,'codex',[1,2,'thread',3,False])
            with sp.Popen(command, env=env, stdin=sp.PIPE, stdout=sp.PIPE, stderr=sp.PIPE, text=True) as relay, \
                    patch.dict(AGENT['main'].__globals__,resolve=lambda:binding), \
                    patch.dict(BRIDGE['call'].__globals__,run=run), patch.dict(os.environ,{},clear=True):
                try:
                    self.assertEqual(relay.stdout.readline(),'ready\n')
                    self.assertTrue(get()['isError'])
                    self.assertEqual(run(['confirm',CONTACT,'automatic','post'],b'')[0],0)
                    (root/('agent-'+CONTACT+'.json')).chmod(0o600)
                    for args in ({'file_id':'/tmp/document'}, {'file_id':'https://example.test'},
                                 {'file_id':FILE.upper()}, {'path':'/tmp/document'}, {'url':'https://example.test'}):
                        self.assertTrue(get(**args)['isError'])
                    self.assertFalse(server.calls)
                    receipt = get()
                    self.assertFalse(receipt['isError'],receipt)
                    path = self.check_file(json.loads(receipt['content'][0]['text']))
                    self.assertEqual(path.parent, private)
                    self.assertEqual(server.calls, [(PATH,'Bearer fake','application/octet-stream')])
                    relay.stdin.write('expire\n')
                    relay.stdin.flush()
                    self.assertEqual(relay.stdout.readline(),'expired\n')
                    self.assertFalse(path.exists())
                    setting.write_text('absent')
                    self.assertTrue(get()['isError'])
                    self.assertFalse(list(private.iterdir()))
                    setting.write_text(private.name)
                    for code, extra in [(403,{}),(302,{'Location':'https://example.test'}),
                                        (200,{'X-SoHub-Name':'..%2Ffile'}), (200,{'X-SoHub-Digest':'f'*64}),
                                        (200,{'X-SoHub-Media':'application/octet-stream'}),
                                        (200,{'Content-Length':'99'}), (200,{'Content-Type':'text/html'})]:
                        server.code, server.fields = code, dict(HEADERS, **extra)
                        self.assertTrue(get()['isError'], (code,extra))
                    server.code, server.fields = 200, HEADERS
                    server.interrupted = True
                    for changes in [{'X-SoHub-Name':'renamed.pdf'}, {'X-SoHub-Offset':'8'},
                                    {'X-SoHub-Digest':'f'*64}]:
                        server.suffix = changes
                        self.assertTrue(get()['isError'])
                    server.suffix = {}
                    final = self.check_file(json.loads(get()['content'][0]['text']))
                    self.assertEqual(server.resumes, [(0,None),(7,HEADERS['X-SoHub-Digest'])]*4)
                    self.assertTrue(get(reply='../../other')['isError'])
                    self.assertTrue(get(reply=MESSAGE)['isError'])  # Missing binding, form media.
                    server.fields = {key:value for key,value in OPAQUE.items() if key != 'X-SoHub-Answer'}
                    self.assertTrue(get(reply=MESSAGE)['isError'])
                    server.fields = OPAQUE
                    self.assertTrue(get()['isError'])  # A chat document cannot be read as a form upload.
                    self.assertTrue(get(reply=CONTACT)['isError'])
                    server.suffix = {'X-SoHub-Answer':CONTACT}
                    self.assertTrue(get(reply=MESSAGE)['isError'])
                    server.suffix = {}
                    receipt = get(reply=MESSAGE)
                    self.assertFalse(receipt['isError'],receipt)
                    document = self.check_file(json.loads(receipt['content'][0]['text']), True)
                    self.assertEqual(document.suffix, '.bin')
                    self.assertEqual(server.answers[-5:], [CONTACT,MESSAGE,MESSAGE,MESSAGE,MESSAGE])
                    # Preserve every byte value across a short response at the exact 8 MiB boundary.
                    server.body = bytes(range(256))*32768
                    digest = hashlib.sha256(server.body).hexdigest()
                    server.fields = dict(OPAQUE, **{'X-SoHub-Digest':digest,'Content-Length':'8388608'})
                    receipt = get(reply=MESSAGE)
                    self.assertFalse(receipt['isError'],receipt)
                    info = json.loads(receipt['content'][0]['text'])
                    self.assertEqual((info['size'],info['digest']), (8388608,digest))
                    large = Path(info['path'])
                    self.assertEqual(large.read_bytes(), server.body)
                finally:
                    relay.stdin.write('stop\n')
                    relay.stdin.flush()
                    relay.wait(timeout=5)
                    server.shutdown()
            self.assertFalse(final.exists())
            self.assertFalse(document.exists())
            self.assertFalse(large.exists())

    @staticmethod
    def response(data, fields):
        reply = Mock(status=200)
        reply.read.return_value = data
        reply.getheader.side_effect = fields.get
        return reply

    def test_channel_resume(self):
        with tempfile.TemporaryDirectory() as work:
            root = Path(work)
            prepare(root)
            (root/'forge').write_text('Basic dGVzdDprZXk=')
            (root/'forge').chmod(0o600)
            factory = Mock()
            link = Workstation(root, Gateway(root,factory))
            self.addCleanup(link.close)
            link.refresh_at,link.exchange = time.time()+120,True
            link.contact, link.settings = CONTACT, dict(form_file_limit=8388608, form_file='auto')
            link.call = Mock()
            start = dict(HEADERS, **{'X-SoHub-Offset':'0', 'X-SoHub-Size':str(len(BODY))})
            tail = dict(start, **{'X-SoHub-Offset':'7', 'Content-Length':str(len(BODY)-7)})
            for fields, body in [(dict(tail, **{'X-SoHub-Name':'changed'}), BODY[7:]),
                                 (dict(tail, **{'X-SoHub-Offset':'8'}), BODY[7:]),
                                 (tail, BODY[7:-1]), (tail, BODY[7:-1]+b'x')]:
                factory.return_value.getresponse.side_effect = [self.response(BODY[:7], start), self.response(body, fields)]
                with self.assertRaises(ValueError):
                    link.download(FILE)
                self.assertFalse(link.downloads)
            factory.return_value.getresponse.side_effect = [self.response(BODY[:7], start), self.response(BODY[7:], tail)]
            self.check_file(link.download(FILE))
            request = factory.return_value.request.call_args
            self.assertEqual(request.args, ('GET',PATH))
            self.assertEqual(request.kwargs['headers']['X-SoHub-Offset'], '7')
            self.assertEqual(request.kwargs['headers']['X-SoHub-Digest'], HEADERS['X-SoHub-Digest'])

    def test_channel_documents(self):
        with tempfile.TemporaryDirectory() as work:
            root = Path(work)
            prepare(root)
            (root/'forge').write_text('Basic dGVzdDprZXk=')
            (root/'forge').chmod(0o600)
            factory = Mock()
            gateway = Gateway(root,factory)
            gateway.refresh = Mock(return_value=dict(contact=CONTACT,instance=str(uuid.uuid4()),
                recipient=str(uuid.uuid4()),until=int(time.time())+600,features=['paired-author','images']))
            link = Workstation(root,gateway)
            self.addCleanup(link.close)
            link.refresh()
            link.settings = dict(form_file_limit=8388608, form_file='auto')
            link.call = Mock()
            sink = io.BytesIO()
            channel = CHANNEL(sink,link)
            other = str(uuid.uuid4())
            docs = [DOCUMENT, dict(DOCUMENT,id=other)]
            content = dict(type='text',version=1,text='Check both',documents=docs)
            args = dict(reply=MESSAGE,file_id=FILE)
            self.assertTrue(channel.emit(incoming(dict(message_id=MESSAGE,content=content,channel='phone'))))
            self.assertEqual(json.loads(sink.getvalue())['params']['meta']['documents'], FILE+','+other)
            self.assertNotIn('.py', str(sink.getvalue()))
            self.assertTrue(channel.call('sohub_file',dict(args,reply=other))['isError'])
            self.assertTrue(channel.call('sohub_file',dict(args,file_id=CONTACT))['isError'])
            factory.assert_not_called()
            reply = factory.return_value.getresponse
            reply.return_value = self.response(BODY,{key:value for key,value in OPAQUE.items() if key != 'X-SoHub-Answer'})
            self.assertTrue(channel.call('sohub_file',args)['isError'])
            for key, value in [('X-SoHub-Answer',other),('X-SoHub-Digest','1'*64),
                               ('X-SoHub-Media','application/pdf'),('X-SoHub-Name','changed.py')]:
                reply.return_value = self.response(BODY,dict(OPAQUE, **{key:value}))
                self.assertTrue(channel.call('sohub_file',args)['isError'],key)
            self.assertFalse(link.downloads)
            first = dict(OPAQUE, **{'X-SoHub-Offset':'0','X-SoHub-Size':str(len(BODY))})
            tail = dict(first, **{'X-SoHub-Offset':'7','Content-Length':str(len(BODY)-7)})
            reply.side_effect = [self.response(BODY[:7], first), self.response(BODY[7:], tail)]
            receipt = channel.call('sohub_file',args)
            self.assertFalse(receipt['isError'],receipt)
            self.check_file(json.loads(receipt['content'][0]['text']), True)
            for call in factory.return_value.request.call_args_list:
                self.assertEqual(call.kwargs['headers']['X-SoHub-Answer'],MESSAGE)
            # A fresh reader must recover the delivered original. It cannot grant a write.
            restart = CHANNEL(io.BytesIO(),link)
            restart.ready.set()
            self.assertTrue(restart.call('sohub_file',args)['isError'])
            original = dict(contact_point_id=CONTACT,instance=link.instance,recipient_id=link.exchange.recipient,
                            messages=[dict(message_id=MESSAGE,attempt_id=str(uuid.uuid4()),channel='phone',content=content)])
            link.settings.update(text='inline', text_limit=16384)
            link.call.return_value = dict(result=original)
            result = restart.call('sohub_message',dict(message_id=MESSAGE))
            self.assertFalse(result['isError'],result)
            self.assertEqual(json.loads(result['content'][0]['text'])['documents'],docs)
            reply.side_effect = None
            reply.return_value = self.response(BODY,OPAQUE)
            link.settings['form_file'] = 'refuse'
            self.assertTrue(restart.call('sohub_file',args)['isError'])
            link.settings['form_file'] = 'inline'
            receipt = restart.call('sohub_file',args)
            self.assertFalse(receipt['isError'],receipt)
            self.assertEqual(json.loads(receipt['content'][0]['text'])['digest'],HEADERS['X-SoHub-Digest'])
            self.assertTrue(restart.call('sohub_post',dict(reply=MESSAGE,message='Replay'))['isError'])

    def test_historical_answer(self):
        uid = lambda: str(uuid.uuid4())
        with tempfile.TemporaryDirectory() as work:
            root = Path(work)
            prepare(root)
            (root/'forge').write_text('Basic dGVzdDprZXk=')
            (root/'forge').chmod(0o600)
            factory = Mock()
            gateway = Gateway(root,factory)
            instance, recipient, question, attempt, image, other = (uid() for _ in range(6))
            lease = dict(contact=CONTACT,instance=instance,recipient=recipient,until=int(time.time())+600,
                         features=['paired-author','images'])
            gateway.refresh = Mock(return_value=lease)
            # Retain only the binding on disk, as after restarting the channel.
            prior = Workstation(root,gateway)
            prior.refresh()
            prior.close()
            link = Workstation(root,gateway)
            self.addCleanup(link.close)
            sink = io.BytesIO()
            channel = CHANNEL(sink,link)
            get = lambda mid=MESSAGE: channel.call('sohub_message',dict(message_id=mid))
            self.assertTrue(get()['isError'])
            channel.ready.set()
            answers = [dict(id='colors',values=['blue','red']),dict(id='log',values=[FILE])]
            row = dict(message_id=MESSAGE,attempt_id=attempt,channel='phone',reply_context=dict(id=question),
                       content=dict(type='text',version=1,text='Mobile evidence',answers=answers))
            page = dict(contact_point_id=CONTACT,instance=instance,recipient_id=recipient,messages=[row])
            photo = (ROOT/'web/icon-192.png').read_bytes()
            ticket = str(int(time.time())+60)+'.'+'1'*64
            checked = []

            def response():
                request = factory.return_value.request.call_args
                method, path = request.args
                self.assertEqual(method,'GET')
                headers = request.kwargs['headers']
                if path == PATH:
                    self.assertEqual(headers['X-SoHub-Answer'],MESSAGE)
                    checked.append('file')
                    return self.response(BODY,dict(HEADERS, **{'X-SoHub-Answer':MESSAGE}))
                if path == '/api/v1/deliveries.poll.v1?reception='+CONTACT:
                    settings = {k+s: 4096 if s == '_limit' else 'auto'
                                for k in ('text','image','form_file') for s in ('','_large','_limit')}
                    body = dict(result=dict(reception=dict(contact_point_id=CONTACT,instance=instance,settings=settings)))
                elif path.startswith('/api/v1/images/'):
                    self.assertEqual(headers['X-SoHub-Original'],other)
                    self.assertEqual(headers['X-SoHub-Attempt'],attempt)
                    checked.append('photo')
                    if '?ticket=' in path:
                        self.assertEqual(path,'/api/v1/images/'+image+'?ticket='+ticket)
                        return self.response(photo,{'Content-Type':'application/octet-stream'})
                    body = dict(type='image/png',ticket=ticket,digest=hashlib.sha256(photo).hexdigest())
                else:
                    self.assertTrue(path.startswith('/api/v1/deliveries.original.v1?contact_point_id='+CONTACT
                                                    +'&instance='+instance+'&message_id='))
                    body = dict(result=page)
                return self.response(json.dumps(body).encode(),{'Content-Type':'application/json'})

            factory.return_value.getresponse.side_effect = response
            record = json.loads(get()['content'][0]['text'])
            self.assertEqual(record,dict(id=MESSAGE,in_reply_to=question,answers=answers,historical=True,text='Mobile evidence'))
            row.update(message_id=other,content=dict(type='text',version=1,text='Photo',images=[image]))
            self.assertFalse(get(other)['isError'])
            result = channel.call('sohub_photo',dict(reply=other,image_id=image))
            self.assertFalse(result['isError'])
            receipt = channel.call('sohub_file',dict(reply=MESSAGE,file_id=FILE))
            self.check_file(json.loads(receipt['content'][0]['text']))
            self.assertTrue(channel.call('sohub_file',dict(reply=other,file_id=FILE))['isError'])
            self.assertEqual(checked,['photo','photo','file'])
            row.update(message_id=MESSAGE,content=dict(type='text',version=1,text='Earlier decision',
                       answers=[dict(id='decision',values=['GO'])]))
            # A historical value cannot make a channel publication possible.
            self.assertTrue(json.loads(get()['content'][0]['text'])['historical'])
            self.assertTrue(channel.call('sohub_post',dict(reply=MESSAGE,message='Replay'))['isError'])
            self.assertEqual(sink.getvalue(),b'')
            self.assertFalse(channel.seen)
            self.assertNotIn(FILE,(root/'receipts.json').read_text())
            for key in ('recipient_id','instance','contact_point_id'):
                with patch.dict(page,{key:uid()}):
                    self.assertTrue(get()['isError'])
            self.assertTrue(get(other)['isError'])
            row['content']['answers']=[dict(id='sohub_read_once_0123456789abcdef',values=['Allow'])]
            self.assertTrue(get()['isError'])
            gateway.refresh.return_value = dict(lease,instance=uid())
            self.assertTrue(get()['isError'])
            self.assertTrue(channel.call('sohub_photo',dict(reply=other,image_id=image))['isError'])
            self.assertEqual(checked,['photo','photo','file'])

    def test_channel(self):
        with tempfile.TemporaryDirectory() as work:
            root = Path(work)
            prepare(root)
            (root/'forge').write_text('Basic dGVzdDprZXk=')
            (root/'forge').chmod(0o600)
            bound = dict(HEADERS, **{'X-SoHub-Answer':MESSAGE})
            reply = self.response(BODY, bound)
            factory = Mock()
            factory.return_value.getresponse.return_value = reply
            gateway = Gateway(root,factory)
            gateway.refresh = Mock(return_value=dict(contact=CONTACT,instance=str(uuid.uuid4()),
                recipient=str(uuid.uuid4()),until=int(time.time())+600,features=['paired-author','images']))
            link = Workstation(root,gateway)
            self.addCleanup(link.close)
            link.refresh()
            link.settings = dict(form_file_limit=8388608, form_file='auto')
            link.call = Mock()
            channel = CHANNEL(io.BytesIO(),link)
            content = dict(type='text',version=1,text='File: "'+FILE+'"',answers=[dict(id='file',values=[FILE])])
            event = incoming(dict(message_id=MESSAGE,content=content,channel='phone',
                                  reply_context=dict(id=str(uuid.uuid4()))))
            args = dict(reply=MESSAGE,file_id=FILE)
            self.assertTrue(channel.call('sohub_file',args)['isError'])
            self.assertTrue(channel.emit(event))
            for changes in (dict(file_id='bad'),dict(reply=CONTACT),dict(file_id=CONTACT),dict(path='bad')):
                self.assertTrue(channel.call('sohub_file', dict(args,**changes))['isError'])
            factory.assert_not_called()
            # A second answer includes the UUID of the first file as ordinary text.
            other = str(uuid.uuid4())
            repeated = dict(content, answers=[dict(id='comment',values=[FILE])])
            self.assertTrue(channel.emit(incoming(dict(message_id=other,content=repeated,channel='phone',
                reply_context=dict(id=str(uuid.uuid4()))))))
            self.assertTrue(channel.call('sohub_file',dict(args,reply=other))['isError'])
            request = factory.return_value.request
            self.assertEqual(request.call_count,1)
            self.assertEqual(request.call_args.kwargs['headers']['X-SoHub-Answer'],other)
            self.assertFalse(link.downloads)
            start = dict(bound, **{'X-SoHub-Offset':'0','X-SoHub-Size':str(len(BODY))})
            tail = dict(start, **{'X-SoHub-Offset':'7','Content-Length':str(len(BODY)-7)})
            factory.return_value.getresponse.side_effect = [self.response(BODY[:7], start), self.response(BODY[7:], tail)]
            receipt = channel.call('sohub_file',args)
            self.assertFalse(receipt['isError'],receipt)
            path = self.check_file(json.loads(receipt['content'][0]['text']))
            self.assertEqual([call.kwargs['headers']['X-SoHub-Answer'] for call in request.call_args_list],
                             [other,MESSAGE,MESSAGE])
            factory.assert_called_with(HUB,timeout=8)
            factory.return_value.getresponse.side_effect = None
            call = factory.return_value.request.call_args
            self.assertEqual(call.args, ('GET',PATH))
            self.assertEqual(call.kwargs['headers']['X-SoHub-Offset'], '7')
            self.assertEqual(call.kwargs['headers']['X-SoHub-Authorization'], 'Bearer '+gateway.credentials['session'])
            with patch('time.time', return_value=time.time()+601):
                link.expire()
            self.assertFalse(path.exists())
            for key, value in [('X-SoHub-Name','bad%2Fname'),('X-SoHub-Name','%00'),
                               ('Content-Length','123'),('X-SoHub-Media','text/html'),('X-SoHub-Digest','wrong')]:
                reply.getheader.side_effect = dict(bound, **{key:value}).get
                self.assertTrue(channel.call('sohub_file',args)['isError'])
            reply.getheader.side_effect = bound.get
            reply.read.return_value = b'x'*8388609
            self.assertTrue(channel.call('sohub_file',args)['isError'])
            reply.read.return_value = BODY
            # A different mobile event obtains task-file access only via a verified task receipt.
            notice, task = str(uuid.uuid4()), str(uuid.uuid4())
            self.assertTrue(channel.emit(dict(kind='message',id=notice,text='Task')))
            self.assertTrue(channel.call('sohub_file',dict(args,reply=notice))['isError'])
            details = dict(id=task,message_id=notice,input_files=[FILE])
            with patch.object(link,'publish',return_value=json.dumps(dict(items=[dict(details,message_id=other)]))):
                self.assertTrue(channel.call('sohub_tasks',dict(reply=notice,task_id=task))['isError'])
            self.assertTrue(channel.call('sohub_file',dict(args,reply=notice))['isError'])
            with patch.object(link,'publish',return_value=json.dumps(dict(items=[details]))):
                self.assertFalse(channel.call('sohub_tasks',dict(reply=notice,task_id=task))['isError'])
            reply.getheader.side_effect = HEADERS.get
            receipt = channel.call('sohub_file',dict(args,reply=notice))
            self.assertFalse(receipt['isError'], receipt)
            self.assertNotIn('X-SoHub-Answer',request.call_args.kwargs['headers'])
            final = self.check_file(json.loads(receipt['content'][0]['text']))
            link.close()
            self.assertFalse(final.exists())


if __name__ == '__main__':
    unittest.main()
