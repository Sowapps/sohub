# @author Florent HAZARD <f.hazard@sowapps.com>
"""Run a private browser, Apache HTTPS, PHP and PostgreSQL against loopback model clients."""
import base64
import hashlib
import os
from pathlib import Path
import runpy
import shutil
import socket
import subprocess as sp
import sys
import tempfile
import time

def run(root, client):
    prefix = Path(os.environ.get('SOHUB_TEST_PREFIX', '/')).resolve()
    modules = prefix / 'usr/lib/apache2/modules'
    doc = Path('public').resolve()
    if any('"' in str(p) or '\n' in str(p) for p in (prefix, doc)):
        raise ValueError('Unsafe fixture path')
    with socket.socket() as sock:
        sock.bind(('127.0.0.1', 0))
        port = sock.getsockname()[1]
    # The fixture has no access to installation secrets or existing databases.
    env = {k: os.environ[k] for k in ('PATH','PHPRC','PHP_INI_SCAN_DIR','LD_LIBRARY_PATH','HOME','PW',
                                     'PLAYWRIGHT_BROWSERS_PATH') if k in os.environ}
    env.update(PGHOST=str(root), PGDATABASE='sohub_browser', LC_ALL='C.UTF-8',
               SOHUB_DSN='pgsql:host='+str(root)+';dbname=sohub_browser',
               SOHUB_ORIGIN='https://hub.sohub.test', SOHUB_ACCOUNT_ORIGIN='https://account.sohub.test',
               SOHUB_MCP_ORIGIN='https://mcp.sohub.test', SOHUB_SIGNING_KEY_FILE=str(root/'issuer.pem'),
               SOHUB_AUDIT_KEY_FILE=str(root/'audit.key'), PORT=str(port), TEST_CERT=str(root/'tls.pem'))
    if os.getenv('SOHUB_TEST_CANCEL') in ('1','choice'):
        env['TEST_CANCEL'] = '1'
        if os.getenv('SOHUB_TEST_CANCEL') == 'choice':
            env['TEST_CHOICE'] = '1'
    if os.getenv('SOHUB_TEST_SHARING') == '1' or env.get('TEST_CANCEL'):
        env.update(SOHUB_AGENT_GUIDE=str(Path('docs/agent.md').resolve()),SOHUB_SESSION_ACTIVITY='1', SOHUB_SESSION_SERVER='Orion', SOHUB_SESSION_PROJECT='Journal')
        env['SOHUB_SESSION_SHARING'] = '1'
        env['SOHUB_SESSION_CAPTURE'] = '1'
        env['SOHUB_SESSION_OUTBOUND'] = '1'
        if client == 'codex':
            env['SOHUB_SESSION_STEERING'] = '1'
            env['SOHUB_SESSION_HUB_QUEUE'] = '1'
    if os.getenv('SOHUB_TEST_RENEWAL') == '1':
        (root/'local').mkdir(mode=0o700)
        env.update(SOHUB_ENROLLMENT_DIR=str(root/'local'), TEST_RENEWAL='1')
        if client == 'codex':
            env['SOHUB_CODEX_BASH_CHILD'] = '1'
    elif os.getenv('SOHUB_TEST_OFFER') == '1' and client == 'codex':
        (root/'local').mkdir(mode=0o700)
        env.update(SOHUB_ENROLLMENT_DIR=str(root/'local'), SOHUB_CODEX_BASH_CHILD='1')
    gateway = None
    if os.getenv('SOHUB_TEST_NGINX'):
        env.update(SOHUB_SESSION_IMAGES='1', SOHUB_IMAGE_DIR=str(root/'images'))
        (root/'images').mkdir(mode=0o700)
    if not env.get('PW'):
        env['PW'] = str(Path(shutil.which('playwright')).resolve().parent)
    def command(*args, data=None):
        return sp.run(args, input=data, capture_output=True, check=True, env=env, timeout=60).stdout

    if 'SOHUB_ENROLLMENT_DIR' in env and 'TEST_RENEWAL' not in env:
        command('openssl','ecparam','-name','prime256v1','-genkey','-noout','-out',root/'push.pem')
        env.update(SOHUB_PUSH_PEM=str(root/'push.pem'), SOHUB_PUSH_CONTACT='mailto:admin@example.org',
                   SOHUB_PUSH_KEY=base64.b64encode(os.urandom(32)).decode(), TEST_OUTAGE=str(root/'outage'))
    (root/'audit.key').write_bytes(os.urandom(32))
    command('openssl','genpkey','-algorithm','RSA','-out',root/'issuer.pem')
    command('openssl','req','-x509','-newkey','rsa:2048','-nodes','-keyout',root/'key.pem','-out',root/'tls.pem',
            '-days','1','-subj','/CN=*.sohub.test','-addext','subjectAltName=DNS:*.sohub.test,DNS:localhost,IP:127.0.0.1')
    pub = command('openssl','pkey','-in',root/'key.pem','-pubout','-outform','der')
    env['PIN'] = base64.b64encode(hashlib.sha256(pub).digest()).decode()
    (root/'httpd.conf').write_text(f"""
ServerRoot "{root}"
DefaultRuntimeDir "{root}"
PidFile "{root}/apache.pid"
ErrorLog "{root}/error.log"
ServerName localhost
Listen 127.0.0.1:{port} https
CustomLog "{root}/requests.log" "%m %U %>s"
LoadModule mpm_prefork_module "{modules}/mod_mpm_prefork.so"
LoadModule authz_core_module "{modules}/mod_authz_core.so"
LoadModule authz_host_module "{modules}/mod_authz_host.so"
LoadModule rewrite_module "{modules}/mod_rewrite.so"
LoadModule ssl_module "{modules}/mod_ssl.so"
LoadModule socache_shmcb_module "{modules}/mod_socache_shmcb.so"
LoadModule headers_module "{modules}/mod_headers.so"
LoadModule php_module "{modules}/libphp8.5.so"
RequestHeader edit Host "^127[.]0[.]0[.]1:{port}$" "hub.sohub.test"
RequestHeader edit Host "^localhost:{port}$" "mcp.sohub.test"
SSLEngine on
SSLCertificateFile "{root}/tls.pem"
SSLCertificateKeyFile "{root}/key.pem"
User #{os.getuid()}
Group #{os.getgid()}
StartServers 4
MaxRequestWorkers 12
ServerLimit 12
MinSpareServers 1
MaxSpareServers 5
KeepAliveTimeout 1
DocumentRoot "{doc}"
<Directory />
    Require all denied
</Directory>
<Directory "{doc}">
    Require local
    Options FollowSymLinks
    AllowOverride None
    CGIPassAuth On
    RewriteEngine On
    RewriteCond "{root}/outage" -f
    RewriteRule ^(api/v1/deliveries[.]poll[.]v1|mcp)$ - [R=503,L]
    RewriteRule ^ /index.php [END]
    <Files "index.php">
        SetHandler application/x-httpd-php
    </Files>
</Directory>
""")
    cluster = root/'database'
    command('initdb','-D',cluster,'--auth-local=trust','--auth-host=reject','--locale=C.UTF-8')
    try:
        command('pg_ctl','-D',cluster,'-o',f"-c listen_addresses='' -k {root} -c jit=off",
                '-l',root/'postgres.log','-w','start')
        command('createdb',env['PGDATABASE'])
        command('php','scripts/migrate.php')
        env['LINK'] = command('php','scripts/install.php',data=b'Studio\nAlex\nalex@example.org\n').decode().strip()
        server = sp.Popen([prefix/'usr/sbin/apache2','-f',root/'httpd.conf','-DFOREGROUND'],
                          env={k:v for k,v in env.items() if k != 'LINK'},start_new_session=True)
        try:
            time.sleep(.6)
            if server.poll() is not None:
                raise RuntimeError('Test Apache startup failed')
            if env.get('SOHUB_IMAGE_DIR'):
                with socket.socket() as sock:
                    sock.bind(('127.0.0.1', 0))
                    front = sock.getsockname()[1]
                # Match the development gateway, with loopback HTTPS on both sides.
                config = Path('docker/nginx.conf').read_text().replace('/tmp/', str(root)+'/')
                config = config.replace('listen 8080;', f'''listen 127.0.0.1:{front} ssl;
                    ssl_certificate {root}/tls.pem;
                    ssl_certificate_key {root}/key.pem;''')
                config = config.replace('sohub:80',f'127.0.0.1:{port}').replace('http://$backend','https://$backend')
                config = config.replace('/var/lib/sohub-images/',str(root)+'/images/')
                config = config.replace('proxy_set_header Host $http_host;', '''proxy_set_header Host $upstream_host;''')
                config = config.replace('http {', '''http {
                    map $host $upstream_host {
                        default $host;
                        127.0.0.1 hub.sohub.test;
                        localhost mcp.sohub.test;
                    }''')
                (root/'nginx.conf').write_text(config)
                gateway = sp.Popen([os.environ['SOHUB_TEST_NGINX'], '-p', str(root), '-c', str(root/'nginx.conf'),
                                    '-e', 'stderr', '-g', 'daemon off;'], env=env)
                time.sleep(.4)
                if gateway.poll() is not None:
                    raise RuntimeError('Test gateway startup failed')
                env['PORT'] = str(front)
            saved = os.environ.copy()
            try:
                os.environ.clear()
                os.environ.update(env)
                runpy.run_path('tests/terminal.py')['probe'](client, browser=True)
            except Exception:
                # The disposable cluster disappears on exit. Only report known
                # categories, never statements, parameters or request contents.
                log = (root/'postgres.log').read_text(errors='replace')
                for reason in ('lock timeout', 'statement timeout', 'deadlock detected', 'could not serialize access'):
                    print('Fixture database', reason, log.count(reason), flush=True)
                raise
            finally:
                os.environ.clear()
                os.environ.update(saved)
        finally:
            if gateway and gateway.poll() is None:
                gateway.terminate()
                gateway.wait(timeout=10)
            if server.poll() is None:
                server.terminate()
            server.wait(timeout=10)
    finally:
        if (cluster/'postmaster.pid').exists():
            command('pg_ctl','-D',cluster,'-m','fast','-w','stop')

if __name__ == '__main__':
    if len(sys.argv)<2 or not all(c in ('codex','claude') for c in sys.argv[1:]):
        sys.exit('Usage: python3 -IB tests/bridge.py codex [claude]')
    if os.getenv('SOHUB_TEST_RENEWAL') == '1':
        runpy.run_path('tests/test_reconnect.py')['check']()
    # The model terminal runs inside this process: a stop signal must reach its cleanup and ours.
    runpy.run_path('tests/terminal.py')['interruptible']()
    for name in sys.argv[1:]:
        with tempfile.TemporaryDirectory(prefix='sohub-browser-',dir='/tmp') as tmp:
            run(Path(tmp), name)
