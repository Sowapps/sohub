# @author Florent HAZARD <f.hazard@sowapps.com>
"""Exercise real terminal UIs against a loopback-only synthetic model."""
import os, re, json, shlex, shutil, subprocess as sp, sys, tempfile, threading, time
from pathlib import Path
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

SAMPLE = 'A UTF-8 test with café, spaces and punctuation. This sentence continues onto the next line.'
REPLY = 'Echo local 42'

class Handler(BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass
    def do_GET(self):
        self.send_error(404)
    def do_POST(self):
        body = self.rfile.read(int(self.headers.get('Content-Length',0)))
        obj=json.loads(body)
        chat=obj.get('input',obj.get('messages',[]))
        users=[c['content'] for c in chat if c.get('role')=='user']
        parts=users[-1] if users else []
        if isinstance(parts, str):
            parts=[{'text':parts}]
        matched=any(re.fullmatch(r'\[SoHub [a-f0-9-]{36}\] '+re.escape(SAMPLE),item.get('text','')) for item in parts)
        if matched:
            self.server.receipts.append(SAMPLE)
            self.server.accepted.set()
            self.server.release.wait(10)
        text=REPLY if matched else 'Fixture metadata'
        if self.path.startswith('/v1/responses'):
            msg=dict(id='msg_1',type='message',role='assistant',status='completed',content=[dict(type='output_text',text=text,annotations=[])])
            events=[
                dict(type='response.created',response=dict(id='resp_1',object='response',status='in_progress',output=[])),
                dict(type='response.output_item.done',output_index=0,item=msg),
                dict(type='response.completed',response=dict(id='resp_1',object='response',status='completed',output=[msg]))]
        elif self.path.startswith('/v1/messages'):
            events=[
              dict(type='message_start',message=dict(id='msg_1',type='message',role='assistant',content=[],model=obj['model'],stop_reason=None,stop_sequence=None,usage=dict(input_tokens=10,output_tokens=0))),
              dict(type='content_block_start',index=0,content_block=dict(type='text',text='')),
              dict(type='content_block_delta',index=0,delta=dict(type='text_delta',text=text)),
              dict(type='content_block_stop',index=0),
              dict(type='message_delta',delta=dict(stop_reason='end_turn',stop_sequence=None),usage=dict(output_tokens=4)),
              dict(type='message_stop')]
        else:
            return self.send_error(404)
        self.send_response(200)
        self.send_header('Content-Type','text/event-stream')
        self.end_headers()
        for event in events:
            self.wfile.write(('event: '+event['type']+'\ndata: '+json.dumps(event)+'\n\n').encode())

def probe(client, browser=False):
    with tempfile.TemporaryDirectory(prefix='sohub-test-') as name, ThreadingHTTPServer(('127.0.0.1',0),Handler) as server:
        root=Path(name)
        work=root/'test'
        work.mkdir()
        (root/'tmp').mkdir()
        url='http://127.0.0.1:'+str(server.server_port)
        server.receipts=[]
        server.accepted=threading.Event()
        server.release=threading.Event()
        threading.Thread(target=server.serve_forever,daemon=True).start()
        env=dict(HOME=name, PATH="/usr/local/bin:/usr/bin:/bin",TERM="xterm-256color",LANG="C.UTF-8",
                 TMPDIR=name+'/tmp', DISABLE_AUTOUPDATER='1', DISABLE_TELEMETRY='1', CLAUDE_CODE_DISABLE_NONESSENTIAL_TRAFFIC='1',
                 OTEL_SDK_DISABLED='true',HTTPS_PROXY='http://127.0.0.1:1',HTTP_PROXY='http://127.0.0.1:1',
                 NO_PROXY='localhost,127.0.0.1',CLAUDE_CONFIG_DIR=name+'/.claude',CODEX_HOME=name+'/.codex',
                 ANTHROPIC_API_KEY='local-only', ANTHROPIC_BASE_URL=url)
        assert client in ('claude','codex')
        exe=shutil.which(client)
        if client=='codex':
            cfg=root/'.codex'
            cfg.mkdir()
            (cfg/'config.toml').write_text(f"""
model_provider = "fixture"
model = "gpt-5.4"
check_for_update_on_startup = false
[analytics]
enabled = false
[model_providers.fixture]
name = "fixture"
base_url = "{url}/v1"
wire_api = "responses"
supports_websockets = false
[projects."{work}"]
trust_level = "trusted"
""")
            args=[exe,'--no-daemon','--sandbox','read-only','--no-alt-screen']
        else:
            cfg=root/'.claude'
            cfg.mkdir()
            (cfg/'.claude.json').write_text(json.dumps({'hasCompletedOnboarding':True,'theme':'dark','lastOnboardingVersion':'2.1.347'}))
            args=[exe,'--model','sonnet','--tools','','--strict-mcp-config','--setting-sources','']
        def mux(*a,check=True):
            r=sp.run(['tmux','-S',name+'/socket','-f','/dev/null',*a],cwd=work,env=env,capture_output=True,text=True,timeout=5,check=check)
            return r.stdout.strip()
        try:
            target=mux('new-session','-d','-P','-F','#{pane_id}','-s','test','-x','120','-y','38',shlex.join(['exec',*args]))
            def screen():
                return mux('capture-pane','-p','-t',target)
            def until(check, label):
                deadline=time.monotonic()+10
                while time.monotonic()<deadline:
                    if check():
                        return
                    time.sleep(.03)
                raise RuntimeError(label+' '+screen()[-700:])
            time.sleep(2.4)
            if client=='claude' and 'Yes, I trust this folder' in screen() and str(work) in screen():
                mux('send-keys','-t',target,'Down','Enter')
                time.sleep(2)
            if client=='claude' and 'Do you want to use this API key?' in screen() and 'local-only' in screen():
                mux('send-keys','-t',target,'Up','Enter')
                time.sleep(2)
            def ready():
                snapshot=screen()
                if client=='codex':
                    return '› Ask Codex' in snapshot
                return ('❯ ' in snapshot and 'Claude Code' in snapshot and
                        'trust this folder' not in snapshot and 'API key?' not in snapshot)
            until(ready,'startup')
            other=mux('new-window','-P','-F','#{pane_id}','-n','other','exec cat')
            assert mux('display-message','-p','#{pane_id}')==other and other!=target

            mux('send-keys','-t',target,'-l','--','Prepare this temporary session')
            time.sleep(.4)
            mux('send-keys','-t',target,'Enter')
            until(lambda:'Fixture metadata' in screen(),'prepare')
            time.sleep(.6)
            logs=list((cfg/('sessions' if client=='codex' else 'projects')).rglob('*.jsonl'))
            assert len(logs)==1
            if client == 'codex' and not browser:
                # Close and resume this fixture only. Retain the same transcript.
                ident = logs[0].name[-42:-6]
                mux('kill-pane', '-t', target)
                time.sleep(.65)
                args = [exe, 'resume', '--no-daemon', '--sandbox', 'read-only', ident]
                target = mux('new-window', '-d', '-P', '-F', '#{pane_id}', '-n', 'resume', shlex.join(['exec', *args]))
                time.sleep(2.4)
                until(ready, 'resume')
            if browser:
                ledger = root / 'ledger'
                ledger.mkdir(mode=0o700)
                server.release.set()
                settings = dict(os.environ, TEST_SOCKET=name+'/socket', TEST_PANE=target, TEST_SAMPLE=SAMPLE,
                                TEST_EXE=exe, TEST_NAME=client, TEST_LOG=str(logs[0]), TEST_LEDGER=str(ledger))
                sp.run(['node', 'tests/bridge.cjs'], env=settings, timeout=160, check=True)
                assert server.receipts == [SAMPLE]
                assert not mux('capture-pane','-p','-t',other)
                print(client, 'one model receipt, neighboring pane untouched')
                return
            with sp.Popen(['php','-d','display_errors=stderr','tests/terminal.php',name,target,client,exe,SAMPLE,str(logs[0])],
                          stdin=sp.PIPE,stdout=sp.PIPE,text=True) as adapter:
                def check(command,expected):
                    print(command,file=adapter.stdin,flush=True)
                    result=adapter.stdout.readline().strip()
                    assert result==expected,(client,command,result,expected,screen()[-420:])
                check('ready','yes')
                for pause, resume in [
                    (['copy-mode','-t',target], ['send-keys','-t',target,'-X','cancel']),
                    (['set-window-option','-t',target,'synchronize-panes','on'],
                     ['set-window-option','-t',target,'synchronize-panes','off'])
                ]:
                    mux(*pause)
                    check('observe','active')
                    check('ready','no')
                    check('send','deferred')
                    mux(*resume)
                    check('ready','yes')
                    assert '[SoHub' not in screen()
                check('command','deferred')
                check('repeat-command','no')
                if client=='codex':
                    mux('send-keys','-t',target,'-l','--','/permissions')
                    time.sleep(.4)
                    mux('send-keys','-t',target,'Enter')
                    until(lambda:'Update Model Permissions' in screen(),'permission menu')
                    check('ready','no')
                    check('send','deferred')
                    mux('send-keys','-t',target,'Escape')
                    until(ready,'close menu')
                mux('send-keys','-t',target,'-l','--','DRAFT')
                until(lambda:'DRAFT' in screen(),'draft')
                mux('send-keys','-t',target,'Home')
                time.sleep(.2)
                check('ready','no')
                check('send','deferred')
                assert 'DRAFT' in screen() and '[SoHub' not in screen()
                mux('send-keys','-t',target,'End',*(['BSpace']*5))
                until(lambda:'DRAFT' not in screen() and ready(),'reset')
                time.sleep(.3)
                check('ready','yes')
                check('send','transmitted')
                check('replay','transmitted')
                assert server.accepted.wait(5)
                time.sleep(.4)
                check('ready','no')
                check('answer','waiting')
                check('send','deferred')
                check('replay','deferred')
                server.release.set()
                until(lambda:REPLY in screen(),'reply')
                assert server.receipts==[SAMPLE]
                assert not mux('capture-pane','-p','-t',other)
                time.sleep(.6)
                check('answer','sent')
                check('answer','waiting')
                check('ready','yes')
                print('send',file=adapter.stdin,flush=True)
                until(lambda:screen().count('[SoHub')>=2,'second paste')
                mux('send-keys','-t',target,'-l','--','RACE')
                assert adapter.stdout.readline().strip()=='unknown'
                check('replay','unknown')
                assert 'RACE' in screen() and server.receipts==[SAMPLE]
                print(client,'PASS draft, command, busy, pinned UTF-8, replay and concurrent typing')
        finally:

            server.release.set()
            mux('kill-server',check=False)
            server.shutdown()
if __name__ == '__main__':
    if len(sys.argv) < 2 or not all(c in ('codex', 'claude') for c in sys.argv[1:]):
        sys.exit('Usage: python3 -IB tests/terminal.py codex [claude]')
    for client in sys.argv[1:]:
        probe(client)
