#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Check the real Forge gateway configuration with a disposable upstream and browser."""
import http.client
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
import json
import os
from pathlib import Path
import runpy
import shutil
import socket
import subprocess as sp
import tempfile
import threading
import time
from unittest.mock import Mock, patch

root = Path(__file__).resolve().parents[1]
deploy = runpy.run_path(str(root/'scripts/dev/deploy.py'))
android = runpy.run_path(str(root/'scripts/dev/android-check.py'))
main = deploy['run'].__globals__
nginx = os.environ.get('SOHUB_TEST_NGINX','nginx')
preflight = ('run','--rm','--no-deps','--pull','never','-T','gateway-check')
destination = '/app/access?screen=synthetic'
manifest = '/app/manifest.webmanifest'


class Backend(BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def serve(self):
        state = self.server
        state.observations.append((self.command,self.path,self.headers.get('Referer')))
        if state.mode == 'reject':
            self.send_response(503)
            self.send_header('Content-Type','application/json')
            self.send_header('X-Example','original')
            self.end_headers()
            self.wfile.write(b'{"error":"application"}')
            return
        if state.mode == 'browser' and self.path == manifest:
            state.probes += 1
            if state.probes == 2:
                return self.body('text/html',b'<p>Sign in</p>')
            if state.probes == 3:
                return self.body('application/manifest+json',b'{"id":"other"}')
            if state.probes == 4:
                state.mode = 'ready'
        if state.mode == 'ready':
            if self.path == manifest:
                return self.body('application/manifest+json; charset=UTF-8',(root/'web/manifest.webmanifest').read_bytes())
            if self.path == destination:
                return self.body('text/html',b'<h1>Restored</h1>')
        # The gateway saw a connection close with no response. A write may have arrived.
        self.close_connection = True

    do_GET = do_POST = do_HEAD = serve

    def body(self, kind, value):
        self.send_response(200)
        self.send_header('Content-Type',kind)
        self.end_headers()
        self.wfile.write(value)


def request(method,path,**headers):
    connection = http.client.HTTPConnection('127.0.0.1',port,timeout=4)
    try:
        connection.request(method,path,headers=headers)
        result = connection.getresponse()
        return result.status,{key.lower():value for key,value in result.getheaders()},result.read()
    finally:
        connection.close()


def recovery_probe():
    with patch('http.client.HTTPConnection') as connection:
        response = connection.return_value.getresponse.return_value
        kind = 'application/manifest+json'
        actual = (root/'web/manifest.webmanifest').read_bytes()
        for status,mime,body,ok in [
                (503,kind,actual,False),(200,'text/html',actual,False),(200,kind,b'{',False),
                (200,kind,b'{"id":"/app/","start_url":"/other"}',False),
                (200,kind,b'{"id":"other","start_url":"/app/"}',False),
                (200,kind,actual+b' '*16384,False),(200,kind+'; charset=UTF-8',actual,True)]:
            response.status = status
            response.getheader.return_value = mime
            response.read.return_value = body
            assert deploy['gateway']() is ok
        response.read.assert_called_with(16385)
        response.read.side_effect = TimeoutError()
        assert not deploy['gateway']()


def validate(candidate):
    # Emulate a different uid/gid, then use the real local parser with a private pid and temp paths.
    for name in ('nginx.conf','public/assetlinks.json','public/maintenance.html'):
        if not (candidate/name).stat().st_mode & 0o004:
            raise PermissionError(name)
    with tempfile.TemporaryDirectory() as work:
        config = Path(work)/'nginx.conf'
        config.write_text((candidate/'nginx.conf').read_text().replace('/tmp/',work+'/'))
        sp.run([nginx,'-t','-p',work,'-c',config,'-g','daemon off;'],
               check=True,capture_output=True,timeout=10)


def deployment(public):
    calls = []

    def compose(*args,env=None):
        marked = (public/'migration').exists()
        calls.append((args,marked))
        if args == preflight:
            assert env['SOHUB_GATEWAY'] == str(public.parent)
            validate(public.parent)
        else:
            assert os.environ['SOHUB_GATEWAY'] == str(public.parent)
        if args[0] == 'stop':
            raise RuntimeError('interrupted replacement')

    mounts = [dict(Type='bind',RW=False,Source=str(public.parent/name),Destination=destination)
              for name,destination in [('nginx.conf','/etc/nginx/nginx.conf'),('public','/var/lib/sohub-public')]]
    def inspect(*names):
        return {name:dict(id=name,started='original',live=True,mounts=mounts)
                for name in names if name not in deploy['APP'] and (name!='gateway' or len(calls)>1)}
    state = public.parent.parent.parent/'deployment.json'
    with patch.dict(main,STATE=state,compose=compose,inspect=inspect,configure=Mock(),gateway=Mock(return_value=True)), \
            patch.dict(deploy['release'],compatible=lambda *args:False):
        try:
            deploy['deliver']({'stack':'prior'},{'revision':'candidate','stack':'new'},'schema',False)
            raise AssertionError('Expected interrupted replacement')
        except RuntimeError as exc:
            assert str(exc) == 'interrupted replacement'
    assert calls[0] == (preflight,False)
    assert calls[1][0][-2:] == ('--force-recreate','gateway') and not calls[1][1]
    assert [args[-1] for args,marked in calls if args[0] == 'exec' and not marked] == [
        '/etc/nginx/nginx.conf','/var/lib/sohub-public/maintenance.html','/var/lib/sohub-public/assetlinks.json']
    assert calls[-1] == (('stop',*deploy['APP']),True)
    assert json.loads(state.read_text())['migration']['stage']=='database'
    assert (public/'migration').stat().st_size==0
    (public/'migration').unlink()
    assert not list(public.glob('update-*'))


def refusals(server,public,source):
    server.mode = 'ready'
    original = source.read_bytes()
    state = source.parent/'state.json'
    current = dict(revision='live',runtime='runtime',stack='live',image='image')
    saved = json.dumps(dict(current=current))
    state.write_text(saved)
    for case in ('unreadable','broken','drift','restart'):
        calls = []
        source.write_bytes(original+b'\n# '+case.encode()+b'\n')
        if case == 'broken':
            source.write_bytes(original+b'\ninvalid_gateway_test;\n')

        def compose(*args,env=None):
            calls.append(args)
            assert args == preflight
            candidate = Path(env['SOHUB_GATEWAY'])
            assert candidate != public.parent
            if case in ('unreadable','restart'):
                (candidate/'nginx.conf').chmod(0o600)
            validate(candidate)
            if case == 'drift':
                (candidate/'public'/'unexpected').touch()

        def inspect(*names):
            return {name:dict(id=name,started='original',live=True) for name in names}

        with patch.dict(main,compose=compose,inspect=inspect,configure=Mock(),STATE=state,gateway=lambda:True,
                        transition=Mock(return_value='code'),image_id=Mock(return_value='image')), \
                patch.dict(deploy['release'],tracked=Mock(),head=lambda:'live',runtime=lambda *args:'runtime'):
            try:
                if case == 'restart':
                    deploy['run']('start')
                else:
                    deploy['deliver'](current,{'revision':'next','stack':'new'},'stack',False)
                raise AssertionError('Expected refusal before replacing the gateway')
            except PermissionError as exc:
                assert case in ('unreadable','restart') and str(exc) == 'nginx.conf'
            except sp.CalledProcessError as exc:
                assert case == 'broken' and b'invalid_gateway_test' in exc.stderr
            except ValueError as exc:
                assert case == 'drift' and str(exc) == 'Unexpected gateway file.'
        assert calls == [preflight] and state.read_text() == saved
        assert os.environ['SOHUB_GATEWAY'] == str(public.parent)
        assert (public.parent/'nginx.conf').read_bytes() == original and not list(public.glob('update-*'))
        assert request('GET',destination)[2] == b'<h1>Restored</h1>'
    source.write_bytes(original)
    server.mode = 'offline'


def exercise(server, public):
    html = {'Accept':'text/html','Sec-Fetch-Dest':'document'}
    for path in ['/','/app/',destination]:
        status,headers,body = request('GET',path,**html)
        assert status == 503 and headers['content-type'] == 'text/html', (status,headers)
        assert body == (root/'docker/maintenance.html').read_bytes()
        assert 'x-sohub-updating' not in headers and headers['cache-control'] == 'no-store'
        assert b'synthetic' not in body and headers['referrer-policy'] == 'no-referrer'
    # A logical document refresh with a scope header is still a data read.
    for method,path,extra in [('GET','/app/access',{'X-SoHub-View':'fixture'}),
                               ('GET','/app/',{'Sec-Fetch-Dest':'empty'}),
                               ('GET','/callback?code=one',{}),('GET','/api/v1/devices.list.v1',{}),
                               ('GET','/app/',{'Host':'other.example'}),('POST','/app/',{}),
                               ('POST','/mcp',{}),('POST','/api/v1/messages.send.v1',{})]:
        before = len(server.observations)
        status,headers,body = request(method,path,**(html|extra))
        assert status == 503 and headers['content-type'] == 'application/json', (method,path,status,headers)
        error = json.loads(body)['error']
        assert error['code'] == 'unavailable' and not error['retryable']
        assert server.observations[before:] == [(method,path,None)], 'Unexpected retry'
    assert request('GET','/_sohub_images/fixture')[0] == 404
    assert request('GET','/maintenance.html',**html)[0] == 503
    server.mode = 'reject'
    for path in ['/mcp','/api/v1/messages.send.v1']:
        status,headers,body = request('POST',path)
        assert status == 503 and headers['x-example'] == 'original' and body == b'{"error":"application"}'
    server.mode = 'offline'
    cert = json.loads((public/'assetlinks.json').read_bytes())[0]['target']['sha256_cert_fingerprints'][0]
    android['assetlinks']('https://host.example',cert,lambda origin,method,path:request(method,path))
    links = android['LINKS']
    assert request('GET',links,Host='other.example')[0] == 404
    assert request('GET','/other/..'+links)[0] == 404
    assert request('POST',links)[0] == 405
    stale = public/('update-'+str(int(time.time())//100-1))
    stale.touch()
    assert 'x-sohub-updating' not in request('GET',manifest)[1]
    migration = public/'migration'
    migration.touch()
    assert request('GET',manifest)[1]['x-sohub-updating']=='1'
    status,headers,body=request('GET','/app/',**html)
    assert status==503 and headers['x-sohub-updating']=='1' and body==(root/'docker/maintenance.html').read_bytes()
    migration.unlink()
    assert 'x-sohub-updating' not in request('GET',manifest)[1]
    with deploy['updating']():
        assert request('GET',manifest)[1]['x-sohub-updating'] == '1'
        assert request('GET','/app/',**html)[2] == (root/'docker/maintenance.html').read_bytes()
        assert request('GET',links)[0] == 200
        server.mode = 'browser'
        server.observations.clear()
        server.probes = 0
        env = os.environ.copy()
        env.setdefault('PW',str(Path(shutil.which('playwright')).resolve().parent))
        sp.run(['node',root/'tests/maintenance.cjs',f'http://127.0.0.1:{port}'+destination],
               env=env,check=True,timeout=45)
        pages = [path for method,path,_ in server.observations if path == destination]
        assert pages == [destination,destination] and server.probes == 4, server.observations
        assert all(method == 'GET' and not ref for method,path,ref in server.observations if path == manifest)
    assert list(public.glob('update-*')) == [stale]


recovery_probe()
os.umask(0o077)
with tempfile.TemporaryDirectory() as work, ThreadingHTTPServer(('127.0.0.1',0),Backend) as server:
    directory = Path(work)
    server.mode = 'offline'
    server.observations = []
    threading.Thread(target=server.serve_forever,daemon=True).start()
    with socket.socket() as sock:
        sock.bind(('127.0.0.1',0))
        port = sock.getsockname()[1]
    source = directory/'checkout.conf'
    source.write_bytes((root/'docker/nginx.conf').read_bytes())

    def snapshot(command,path):
        assert command == 'show' and path in ('HEAD:docker/nginx.conf','HEAD:docker/maintenance.html')
        return (source if path.endswith('.conf') else root/'docker/maintenance.html').read_bytes()

    deploy['release']['git'] = snapshot
    with patch.dict(main,PRIVATE=directory):
        public = deploy['gateway_directory']()/'public'
    assert source.stat().st_mode & 0o777 == 0o600
    assert (public.parent/'nginx.conf').stat().st_mode & 0o777 == 0o444
    assert public.parent.parent.stat().st_mode & 0o777 == 0o700
    config = (public.parent/'nginx.conf').read_text().replace('/tmp/',work+'/')
    config = config.replace('listen 8080;',f'listen 127.0.0.1:{port};').replace('sohub.forge.sowapps.com','127.0.0.1')
    config = config.replace('sohub:80',f'127.0.0.1:{server.server_port}').replace('/var/lib/sohub-public',str(public))
    path = directory/'nginx.conf'
    path.write_text(config)
    with patch.dict(main,PRIVATE=directory):
        deployment(public)
        assert {file.name for file in public.iterdir()} == {'maintenance.html','assetlinks.json'}
        assert all(file.stat().st_mode & 0o777 == 0o444 for file in public.iterdir())
        assert public.stat().st_mode & 0o777 == 0o755
        process = sp.Popen([nginx,'-p',work,'-c',path,'-g','daemon off;'])
        try:
            for _ in range(100):
                if process.poll() is not None:
                    raise RuntimeError('Test gateway failed to start')
                if (directory/'nginx.pid').exists():
                    break
                time.sleep(.02)
            refusals(server,public,source)
            exercise(server,public)
            assert source.stat().st_mode & 0o777 == 0o600
        finally:
            process.terminate()
            process.wait(timeout=5)
            server.shutdown()
print('Gateway staging, refused switches, live fallback, Android association and safe recovery passed.')
