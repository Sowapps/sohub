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


class Endpoint(BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def do_GET(self):
        self.server.calls.append((self.path, self.headers.get('Authorization'), self.headers.get('Accept')))
        self.send_response(self.server.code)
        for key, value in self.server.fields.items():
            self.send_header(key, value)
        self.end_headers()
        self.wfile.write(BODY)


class FormFiles(unittest.TestCase):
    def check_file(self, receipt):
        self.assertEqual(receipt['id'], FILE)
        self.assertEqual(receipt['media'], 'application/pdf')
        self.assertEqual(receipt['digest'], HEADERS['X-SoHub-Digest'])
        self.assertEqual(receipt['name'], 'étude #1.pdf')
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
            server.code, server.fields, server.calls = 200, HEADERS, []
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
                    self.assertEqual(server.calls, [(PATH,'Bearer fake','application/octet-stream')])
                    relay.stdin.write('expire\n')
                    relay.stdin.flush()
                    self.assertEqual(relay.stdout.readline(),'expired\n')
                    self.assertFalse(path.exists())
                    for code, extra in [(403,{}),(302,{'Location':'https://example.test'}),
                                        (200,{'X-SoHub-Name':'..%2Ffile'}), (200,{'X-SoHub-Digest':'f'*64}),
                                        (200,{'X-SoHub-Media':'application/octet-stream'}),
                                        (200,{'Content-Length':'99'}), (200,{'Content-Type':'text/html'})]:
                        server.code, server.fields = code, dict(HEADERS, **extra)
                        self.assertTrue(get()['isError'], (code,extra))
                    server.code, server.fields = 200, HEADERS
                    final = self.check_file(json.loads(get()['content'][0]['text']))
                finally:
                    relay.stdin.write('stop\n')
                    relay.stdin.flush()
                    relay.wait(timeout=5)
                    server.shutdown()
            self.assertFalse(final.exists())

    def test_channel(self):
        with tempfile.TemporaryDirectory() as work:
            root = Path(work)
            prepare(root)
            (root/'forge').write_text('Basic dGVzdDprZXk=')
            (root/'forge').chmod(0o600)
            reply = Mock(status=200)
            reply.read.return_value = BODY
            reply.getheader.side_effect = HEADERS.get
            factory = Mock()
            factory.return_value.getresponse.return_value = reply
            gateway = Gateway(root,factory)
            link = Workstation(root,gateway)
            self.addCleanup(link.close)
            link.refresh_at,link.exchange = time.time()+120,True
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
            receipt = channel.call('sohub_file',args)
            self.assertFalse(receipt['isError'],receipt)
            path = self.check_file(json.loads(receipt['content'][0]['text']))
            factory.assert_called_once_with(HUB,timeout=8)
            call = factory.return_value.request.call_args
            self.assertEqual(call.args, ('GET',PATH))
            self.assertEqual(call.kwargs['headers']['X-SoHub-Authorization'], 'Bearer '+gateway.credentials['session'])
            with patch('time.time', return_value=time.time()+601):
                link.expire()
            self.assertFalse(path.exists())
            for key, value in [('X-SoHub-Name','bad%2Fname'),('X-SoHub-Name','%00'),
                               ('Content-Length','123'),('X-SoHub-Media','text/html'),('X-SoHub-Digest','wrong')]:
                reply.getheader.side_effect = dict(HEADERS, **{key:value}).get
                self.assertTrue(channel.call('sohub_file',args)['isError'])
            reply.getheader.side_effect = HEADERS.get
            reply.read.return_value = b'x'*8388609
            self.assertTrue(channel.call('sohub_file',args)['isError'])
            reply.read.return_value = BODY
            final = self.check_file(link.download(FILE))
            link.close()
            self.assertFalse(final.exists())


if __name__ == '__main__':
    unittest.main()
