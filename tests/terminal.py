# @author Florent HAZARD <f.hazard@sowapps.com>
"""Exercise real terminal UIs against a loopback-only synthetic model."""
import os, re, json, select, shlex, shutil, signal, subprocess as sp, sys, tempfile, threading, time
from pathlib import Path
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

SAMPLE = 'A UTF-8 test with café, spaces and punctuation. This sentence continues onto the next line.'
REPLY = 'Echo local 42'
LONG = 'First line\n' + 'Long text with café and punctuation. ' * 20 + '\nLast\tline.'
ENCODED = json.dumps(LONG, ensure_ascii=False)
SECOND = 'Second answer\nWith another line.'

class Handler(BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass
    def do_GET(self):
        self.send_error(404)
    def queued_photos(self, body):
        content, _, images = body.partition('\nAttached images:\n')
        assert len(images.splitlines()) == 3
        for path in images.splitlines():
            assert re.fullmatch('/tmp/sohub-[a-f0-9]{32}.png', path)
            assert Path(path).read_bytes() == Path('web/icon-192.png').read_bytes()
            self.server.queued_images.append(Path(path))
        self.server.guided.set()
        return content.partition('\nImage IDs: ')[0]

    def do_POST(self):
        body = self.rfile.read(int(self.headers.get('Content-Length',0)))
        obj=json.loads(body)
        chat=obj.get('input',obj.get('messages',[]))
        users=[c['content'] for c in chat if c.get('role')=='user']
        parts=users[-1] if users else []
        if isinstance(parts, str):
            parts=[{'text':parts}]
        matched = None
        for item in parts:
            raw = item.get('text','')
            if raw.startswith(("[SoHub peer notice] ", ": '[SoHub peer notice] ")):
                assert 'No order, GO or automatic reply.' in raw
                self.server.peer_notices = getattr(self.server, 'peer_notices', []) + [raw]
                break
            if raw == 'Active local task' and os.getenv('SOHUB_SESSION_STEERING'):
                self.server.guided.wait(9)
            if os.getenv('SOHUB_AGENT_GUIDE'):
                hint = ' [Mobile via SoHub. Final reply automatic. Read '+os.environ['SOHUB_AGENT_GUIDE']+']'
                if hint in raw:
                    self.server.introduced = True
                    raw = raw.replace(hint,'')
            quoted_reply = re.search(r' \[Reply to [a-f0-9-]{36} · quoted text "(?:Fixture metadata|Pick a priority|Guided result|Synthetic release)"\](\x27?)$', raw)
            if quoted_reply:
                raw = raw[:quoted_reply.start()]+quoted_reply[1]
            match = re.fullmatch(r'\[SoHub ([a-f0-9-]{36})\] (.*)', raw)
            if raw.startswith(": '[SoHub ") and raw.endswith("'"):
                quoted = re.fullmatch(r'\[SoHub ([a-f0-9-]{36})\] (.*)', raw[3:-1])
                body = json.loads(quoted[2])
                match = (raw, quoted[1], ENCODED if body == LONG else body)
            if raw == 'Private browser barrier' and self.server.barrier:
                self.server.barrier.touch()
                # Queue admission and replacing the verified driver are separate
                # deadlines. Only a pending replacement may extend the hold.
                pending = self.server.barrier.with_name('pending-turn')
                deadline = time.monotonic() + 55
                replacing = False
                while self.server.barrier.exists():
                    if not replacing and pending.exists():
                        replacing = True
                        deadline = time.monotonic() + self.server.replacement_timeout + 1
                    if time.monotonic() >= deadline:
                        raise RuntimeError('Browser did not confirm the entire queue in time')
                    time.sleep(.1)
            if raw == 'Hold a private local turn':
                self.server.accepted.set()
                self.server.release.wait(24)
            if raw == 'Local contribution to the phone task':
                self.server.guided.set()
                assert self.server.mixed.wait(24), 'Mixed task was never released'
            if match and re.fullmatch('queue [0-9]', match[2]):
                if self.server.barrier and match[2] == 'queue 1':
                    assert quoted_reply and 'Guided result' in quoted_reply[0]
                self.server.references.append(match[1])
                matched = match[2]
                break
            if match and match[2].startswith('Ordered mobile messages, reply once: '):
                items = json.loads(match[2].partition(': ')[2])
                assert len(items) == len({row['id'] for row in items})
                assert items[0]['id'] == match[1]
                if self.server.barrier:
                    # The browser burst can be collected in one or several polls.
                    assert len(items) in (2,3)
                    texts = []
                    for row in items:
                        body = row['text']
                        value = self.queued_photos(body) if body.startswith('Three images') else body
                        if value == 'queue 1':
                            assert row['reply_context']['excerpt'] == 'Guided result'
                        else:
                            assert 'reply_context' not in row
                        texts.append(value)
                    self.server.grouped[match[1]] = texts
                    self.server.references.append(match[1])
                    matched = texts[0]
                    break
                assert len(items) in (4,5)
                assert items[0]['reply_context'] == dict(id='10000000-0000-4000-8000-000000000001',excerpt='First source')
                assert items[2]['reply_context'] == dict(id='10000000-0000-4000-8000-000000000003')
                assert sum('reply_context' in row for row in items) == 2
                for index, row in enumerate(items,1):
                    text, _, path = row['text'].partition('\nAttached images:\n')
                    if index == 3:
                        text, _, image_id = text.partition('\nImage IDs: ')
                        assert re.fullmatch('[a-f0-9-]{36}', image_id)
                    assert text == 'Part '+str(index)
                    if index == 3:
                        assert re.fullmatch('/tmp/sohub-[a-f0-9]{32}.png', path)
                        self.server.batch_image = Path(path)
                        assert self.server.batch_image.stat().st_mode & 0o077 == 0
                        assert self.server.batch_image.read_bytes() == Path('web/icon-192.png').read_bytes()
                    else:
                        assert not path
                self.server.references.append(match[1])
                matched = 'Forced batch' if len(items) == 4 else 'Ordered batch'
                break
            if match and 'via sohub_message' in match[2]:
                assert 'message_id='+match[1] in match[2] and '.txt' not in match[2] and '/private' not in match[2]
                self.server.references.append(match[1])
                matched = 'Message cue'
                break
            if match and 'Full message from the phone' in match[2]:
                # A text the line cannot carry. The model sees only a private file path.
                body = match[2] if isinstance(match,tuple) else json.loads(match[2])
                path = Path(body.partition('file:\n')[2])
                assert re.fullmatch('/tmp/sohub-[a-f0-9]{32}.txt',str(path))
                assert path.stat().st_mode & 0o077 == 0
                self.server.texts.append((path,path.read_text()))
                self.server.references.append(match[1])
                matched = 'Text file'
                break
            if match and 'Three images' in match[2]:
                body = match[2] if isinstance(match,tuple) else json.loads(match[2])
                matched = self.queued_photos(body)
                self.server.references.append(match[1])
                break
            if match and os.getenv('TEST_RENEWAL') and match[2] == 'After renewal':
                matched = match[2]
                self.server.references.append(match[1])
                break
            if match and match[2] in ('Priority: "High"', 'Studio v1.2.3: "Mettre en production"'):
                assert quoted_reply, 'Question reference missing'
                if match[2].startswith('Studio '):
                    assert 'Synthetic release' in quoted_reply.group(0)
                matched = match[2]
                self.server.references.append(match[1])
                break
            if match and match[2] == 'Please review':
                self.server.guided.set()
                matched = match[2]
                self.server.references.append(match[1])
                break
            if match and os.getenv('SOHUB_SESSION_IMAGES'):
                body = match[2] if isinstance(match,tuple) else json.loads(match[2])
                assert quoted_reply, 'Image lost the chosen reply reference'
                content, _, image = body.partition('\nAttached images:\n')
                assert re.fullmatch('/tmp/sohub-[a-f0-9]{32}.png',image)
                assert Path(image).stat().st_mode & 0o077 == 0
                assert Path(image).read_bytes() == Path('web/icon-192.png').read_bytes()
                self.server.image = Path(image)
                match = (raw,match[1],content.partition('\nImage IDs: ')[0])
            if match and match[2] in (SAMPLE, ENCODED):
                matched = match[2]
                self.server.references.append(match[1])
                break
        if matched:
            if matched == SAMPLE and self.server.barrier and os.getenv('TEST_RENEWAL') and os.getenv('SOHUB_SESSION_SHARING'):
                wait = self.server.barrier.with_name('pending-turn')
                wait.touch()
                deadline = time.monotonic() + self.server.replacement_timeout
                while time.monotonic() < deadline:
                    if not wait.exists(): break
                    time.sleep(.1)
                else: raise RuntimeError('No verified recovery before completion')
            self.server.receipts.append(matched)
            self.server.accepted.set()
            if matched != 'Please review':
                self.server.release.wait(20)
        text={SAMPLE:REPLY, 'Three images':'Photos received', ENCODED:SECOND, 'Please review':'Guided result', 'Text file':'Whole text received', 'After renewal':'Renewal confirmed', 'Priority: "High"':'Priority confirmed'}.get(matched, 'Fixture metadata')
        if matched == 'Studio v1.2.3: "Mettre en production"':
            text = 'Synthetic decision received'
        if matched == 'Ordered batch':
            text = 'Five messages received'
        if matched == 'Forced batch':
            text = 'Four messages received'
        if matched and matched.startswith('queue '):
            text = 'Reply to '+matched
        tool = self.server.mobile_call(chat) if getattr(self.server, 'mobile_call', None) else None
        if tool:
            tool_id = tool[0]+'_'+str(tool[1].get('page', int(tool[0]=='sohub_captures' and 'image_id' in tool[1])))
        if self.path.startswith('/v1/responses'):
            msg=dict(id='msg_1',type='message',role='assistant',status='completed',content=[dict(type='output_text',text=text,annotations=[])])
            if tool:
                msg = dict(id='fc_'+tool_id, type='function_call', namespace='mcp__sohub_session', name=tool[0],
                           call_id='call_'+tool_id, arguments=json.dumps(tool[1]))
            if self.server.approval:
                self.server.approval = False
                msg=dict(id='fc_fixture',type='function_call',name='exec_command',call_id='call_demo',
                    arguments=json.dumps({'cmd':'touch fixture.txt','sandbox_permissions':'require_escalated',
                                          'justification':'Show the local test dialog?'}))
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
        if self.path.startswith('/v1/messages') and tool:
            events[1]['content_block'] = dict(type='tool_use', id='toolu_'+tool_id, name='mcp__sohub-session__'+tool[0], input={})
            events[2]['delta'] = dict(type='input_json_delta', partial_json=json.dumps(tool[1]))
            events[4]['delta']['stop_reason'] = 'tool_use'
        if self.path.startswith('/v1/messages') and self.server.approval and obj.get('tools'):
            self.server.approval = False
            events[1]['content_block']=dict(type='tool_use',id='toolu_123',name='Write',input={})
            events[2]['delta']=dict(type='input_json_delta',partial_json=json.dumps(
                {'file_path':self.server.sample,'content':'not written'}))
            events[4]['delta']['stop_reason']='tool_use'
        self.send_response(200)
        self.send_header('Content-Type','text/event-stream')
        self.end_headers()
        for event in events:
            try:
                self.wfile.write(('event: '+event['type']+'\ndata: '+json.dumps(event)+'\n\n').encode())
            except (BrokenPipeError, ConnectionResetError):
                # The native client can cancel the first in-flight request on steering.
                if (matched == SAMPLE or raw in ('Active local task', 'Hold a private local turn',
                        'Local contribution to the phone task')) and self.server.guided.wait(2):
                    return
                raise

def interruptible():
    """Unwind on a stop signal so that cleanup runs, and let no later signal cut that cleanup short."""
    signals = [s for s in (signal.SIGHUP, signal.SIGINT, signal.SIGTERM) if signal.getsignal(s) != signal.SIG_IGN]
    def stop(number, frame):
        for other in signals:
            # Not SIG_IGN, which the cleanup commands would inherit.
            signal.signal(other, lambda *_: None)
        sys.exit(128+number)
    for number in signals:
        signal.signal(number, stop)

def probe(client, browser=False, full=False, left=False, shell=False, latency=False, discovery=False, incoming=False, peer=False, wrap_only=False):
    with tempfile.TemporaryDirectory(prefix='sohub-test-') as name, ThreadingHTTPServer(('127.0.0.1',0),Handler) as server:
        root=Path(name)
        work=root/'test'
        work.mkdir()
        (root/'tmp').mkdir()
        url='http://127.0.0.1:'+str(server.server_port)
        approval = os.getenv('SOHUB_TEST_DIALOG') == '1' and not browser
        if wrap_only and (client != 'codex' or browser or approval):
            raise ValueError('The wrap check requires a standalone Codex prompt')
        mobile_cancel = browser and os.getenv('TEST_CANCEL') == '1'
        server.approval = approval or mobile_cancel
        server.sample = str(work/'fixture.txt')
        server.barrier = root/"held" if browser else None
        if browser:
            import runpy
            server.replacement_timeout = max(runpy.run_path('scripts/dev/driver.py')['BACKOFF']) + 5
        server.receipts=[]
        server.references=[]
        server.grouped={}
        server.queued_images=[]
        server.texts=[]
        server.guided=threading.Event()
        server.mixed=threading.Event()
        server.accepted=threading.Event()
        server.release=threading.Event()
        threading.Thread(target=server.serve_forever,daemon=True).start()
        env=dict(HOME=name, PATH="/usr/local/bin:/usr/bin:/bin",TERM="xterm-256color",LANG="C.UTF-8",
                 TMPDIR=name+'/tmp', DISABLE_AUTOUPDATER='1', DISABLE_TELEMETRY='1', CLAUDE_CODE_DISABLE_NONESSENTIAL_TRAFFIC='1',
                 OTEL_SDK_DISABLED='true',HTTPS_PROXY='http://127.0.0.1:1',HTTP_PROXY='http://127.0.0.1:1',
                 NO_PROXY='localhost,127.0.0.1',CLAUDE_CONFIG_DIR=name+'/.claude',CODEX_HOME=name+'/.codex',
                 ANTHROPIC_API_KEY='local-only', ANTHROPIC_BASE_URL=url)
        # At rest the real client proposes a next message in dim text. It is not a draft and must never block the phone.
        if full: env['CLAUDE_CODE_ENABLE_PROMPT_SUGGESTION']='1'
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
            # Anchor trust to this new, disposable directory even if a parent
            # looks like a Git worktree. Never approve a shared worktree root.
            if incoming and Path(exe).resolve().name != 'claude':
                # The isolated HOME cannot own the user's versioned Claude installation.
                exe = str(shutil.copy2(exe, root/'claude'))
            sp.run(['git','-c','init.templateDir=','init','-q',str(work)],env=env,check=True,timeout=5)
            cfg=root/'.claude'
            cfg.mkdir()
            (cfg/'.claude.json').write_text(json.dumps({'hasCompletedOnboarding':True,'theme':'dark','lastOnboardingVersion':'2.1.347'}))
            args=[exe,'--model','sonnet','--tools','','--strict-mcp-config','--setting-sources','']
            if full:
                # The operator's interactive layout: alternate screen, native cursor and titled rule.
                args += ['--settings',json.dumps({'tui':'fullscreen'}),'--name','Orion · Claude']
        if incoming:
            import runpy
            incoming = runpy.run_path('tests/terminal-incoming.py')
            if client == 'claude':
                incoming['launch'](client, root, args)
        if approval or mobile_cancel:
            if client == 'codex':
                args += ['--ask-for-approval','on-request']
            else:
                args[args.index('--tools')+1] = 'Write'
                args += ['--permission-mode','manual']
        def mux(*a,check=True):
            r=sp.run(['tmux','-S',name+'/socket','-f','/dev/null',*a],cwd=work,env=env,capture_output=True,text=True,timeout=5,check=check)
            return r.stdout.strip()
        try:
            target=mux('new-session','-d','-P','-F','#{pane_id}','-s','test','-x','120','-y','38',shlex.join(['exec',*args]))
            def screen():
                return mux('capture-pane','-p','-t',target)
            def until(check, label, timeout=10):
                deadline=time.monotonic()+timeout
                while time.monotonic()<deadline:
                    if check():
                        return
                    time.sleep(.03)
                raise RuntimeError(label+' '+screen()[-700:])
            # A cold start under load may paint the disposable fixture after the first sample.
            time.sleep(2.4)
            setup = set()
            def ready():
                snapshot=screen()
                if client=='codex':
                    return '› Ask Codex' in snapshot
                if ('folder' not in setup and 'Yes, I trust this folder' in snapshot
                        and str(work) in (row.strip() for row in snapshot.splitlines())):
                    # The disposable folder chooser can paint before it starts processing keys.
                    # Observe the selection on this exact fixture as in standalone-channel.py.
                    if '❯ Yes, I trust this folder' in snapshot:
                        setup.add('folder')
                        mux('send-keys','-t',target,'Enter')
                        time.sleep(2)
                    elif '❯ No, exit' in snapshot:
                        mux('send-keys','-t',target,'Down')
                        time.sleep(.25)
                    return False
                if 'fixture' not in setup and 'Do you want to use this API key?' in snapshot and 'local-only' in snapshot:
                    setup.add('fixture')
                    mux('send-keys','-t',target,'Up','Enter')
                    time.sleep(2)
                    return False
                return ('❯ ' in snapshot and 'Claude Code' in snapshot and
                        'trust this folder' not in snapshot and 'API key?' not in snapshot)
            # A cold Claude process can draw the footer before the prompt.
            until(ready,'startup',20)
            setup.update(('folder','fixture'))
            if client=='codex' and not browser and not approval:
                # The final cursor is two columns into the next, blank line.
                # Exercise this with the actual client, then remove our own fixture.
                literal='X'*117
                mux('set-buffer','-b','wrapped','--',literal)
                mux('paste-buffer','-b','wrapped','-p','-d','-t',target)
                # Under load the cursor and the pasted text can paint separately.
                # Wait for two matching samples, then exercise the matcher just once.
                previous=None
                def wrapped():
                    nonlocal previous
                    sample=sp.check_output(['tmux','-S',name+'/socket',
                        'display-message','-p','-t',target,'#{cursor_x} #{cursor_y} #{pane_width}',
                        ';','capture-pane','-p','-e','-t',target],text=True,timeout=5)
                    stable=sample==previous
                    previous=sample
                    return stable and sample.startswith('2 ') and literal in sample
                until(wrapped,'stable wrapped Codex input')
                co,_,data=previous.partition('\n')
                probe=r"""require 'vendor/autoload.php';
[$frame,$literal,$coords]=json_decode(stream_get_contents(STDIN),true);
[$x,$y,$width]=array_map('intval',explode(' ',$coords));
$check=fn($expected,$cols)=>Sowapps\SoHub\Link\AgentClient::Codex->matches($frame,$x,$y,$expected,columns:$cols);
if ($x!==2 || !$check($literal,$width) || $check(null,$width)
    || $check(substr($literal,0,-1).'!', $width)
    || $check($literal.'!', $width) || $check($literal, $width+1)) exit(1);
"""
                sp.run(['php','-r',probe],input=json.dumps([data,literal,co]),text=True,check=True)
                mux('send-keys','-t',target,'C-u')
                until(ready,'removed exact fixture')
                print('Exact Codex wrap, changed width, unrelated draft and empty-input refusal passed')
                if wrap_only:
                    return
            other=mux('new-window','-P','-F','#{pane_id}','-n','other','exec cat')
            assert mux('display-message','-p','#{pane_id}')==other and other!=target

            # Under load Codex can consume an early Enter as part of the paste.
            # Observe the disposable prompt first and submit exactly once.
            prepare='Prepare this temporary session'
            mux('send-keys','-t',target,'-l','--',prepare)
            until(lambda:prepare in screen(),'fixture text')
            time.sleep(.4)
            mux('send-keys','-t',target,'Enter')
            if approval:
                until(lambda:'esc to cancel' in screen(),'approval')
                time.sleep(.6)
                logs=list((cfg/('sessions' if client=='codex' else 'projects')).rglob('*.jsonl'))
                assert len(logs)==1
                result=sp.run(['php','tests/terminal.php',name,target,client,exe,SAMPLE,str(logs[0]),LONG],
                              env=dict(os.environ, SOHUB_CODEX_BASH_CHILD='0'),
                              input='state\nready\noffer\nwidget\n',text=True,capture_output=True,timeout=10,check=True)
                assert result.stdout.splitlines()==['permission','no','no','none'], (client,result.stdout,screen()[-420:])
                assert not Path(server.sample).exists() and not mux('capture-pane','-p','-t',other)
                print(client,'verified an actual permission dialog, no key sent')
                return
            until(lambda:('esc to cancel' if mobile_cancel else 'Fixture metadata') in screen(),'prepare')
            time.sleep(.6)
            if browser and not mobile_cancel and os.getenv('SOHUB_SESSION_SHARING') == '1':
                for index in (1,2):
                    mux('send-keys','-t',target,'-l','--',f'Previous input {index}')
                    time.sleep(.4)
                    mux('send-keys','-t',target,'Enter')
                    until(lambda:screen().count('Fixture metadata')>=index+1,'prepare recent history')
                    time.sleep(.6)
            logs=list((cfg/('sessions' if client=='codex' else 'projects')).rglob('*.jsonl'))
            assert len(logs)==1
            if client == 'codex' and (not browser or os.getenv('SOHUB_CODEX_BASH_CHILD') == '1'):
                # Close and resume this fixture only. Retain the same transcript.
                ident = logs[0].name[-42:-6]
                mux('kill-pane', '-t', target)
                time.sleep(.65)
                args = [exe, 'resume', '--no-daemon', '--sandbox', 'read-only', ident]
                if incoming:
                    incoming['launch'](client, root, args)
                if os.getenv('SOHUB_CODEX_BASH_CHILD') == '1':
                    target = mux('new-window', '-d', '-P', '-F', '#{pane_id}', '-n', 'resume', 'exec bash --noprofile --norc -i')
                    time.sleep(.5)
                    mux('set-option', '-p', '-t', target, 'window-style', 'fg=#cacaca,bg=#202020')
                    args += ['--no-alt-screen', '-c', 'tui.fullscreen_transcript=false',
                             '-c', 'tui.status_line=["current-dir","git-branch","model-with-reasoning","context-used"]']
                    mux('send-keys', '-t', target, '-l', '--',
                        'unset TMUX TMUX_PANE; export TERM=xterm-256color COLORTERM=truecolor; '+shlex.join(args))
                    mux('send-keys', '-t', target, 'Enter')
                else:
                    target = mux('new-window', '-d', '-P', '-F', '#{pane_id}', '-n', 'resume', shlex.join(['exec', *args]))
                time.sleep(2.4)
                # The editor placeholder is painted before the resumed transcript is attached.
                # Require the known prior turn, without weakening any binding check in the driver.
                def resumed():
                    snapshot = screen()
                    return 'Resuming session' not in snapshot and 'Fixture metadata' in snapshot and ready()
                until(resumed, 'resume')
            if shell:
                # Same conversation, started again from an interactive shell, as an operator does.
                mux('kill-pane','-t',target)
                time.sleep(.65)
                target=mux('new-window','-d','-P','-F','#{pane_id}','-n','resume','exec bash --noprofile --norc -i')
                time.sleep(.4)
                mux('send-keys','-t',target,'-l','--','unset TMUX TMUX_PANE; '+shlex.join([*args,'--resume',logs[0].stem]))
                mux('send-keys','-t',target,'Enter')
                until(lambda:'Fixture metadata' in screen() and ready(),'resume from a shell')
                time.sleep(1)
            if browser:
                ledger = root / 'ledger'
                ledger.mkdir(mode=0o700)
                server.release.set()
                settings = dict(os.environ, TEST_SOCKET=name+'/socket', TEST_PANE=target, TEST_SAMPLE=SAMPLE, TEST_LONG=LONG, TEST_SECOND=SECOND,
                                TEST_EXE=exe, TEST_NAME=client, TEST_LOG=str(logs[0]), TEST_LEDGER=str(ledger),
                                TEST_REPLACEMENT_SECONDS=str(server.replacement_timeout))
                # The renewed private pair waits separately for a real client hint (up to 28 s)
                # and the subsequent idle boundary (15 s). Preserve the earlier phone budget.
                peer_session = settings.get('TEST_RENEWAL') and settings.get('SOHUB_SESSION_SHARING')
                # The isolated login may wait for one request budget reset before the upload.
                admission = 60 if peer_session and settings.get('SOHUB_SESSION_IMAGES') else 0
                sp.run(['node', 'tests/bridge.cjs'], env=settings, timeout=(203 if peer_session else 160)+admission, check=True)
                if mobile_cancel:
                    assert not mux('capture-pane','-p','-t',other)
                    assert 'esc to cancel' not in screen()
                    assert not Path(server.sample).exists(), 'The permission must never be granted'
                    assert server.receipts == [SAMPLE] and len(server.references)==1
                    print(client, 'permission closed through the mobile control, neighboring pane untouched')
                    return
                if settings.get("SOHUB_AGENT_GUIDE"):
                    assert getattr(server,"introduced",False), "Missing SoHub channel instructions"
                expected = [SAMPLE] if settings.get('SOHUB_SESSION_SHARING') else [SAMPLE, ENCODED, SAMPLE]
                if settings.get('SOHUB_SESSION_STEERING'):
                    expected.append('Please review')
                    if settings.get('SOHUB_SESSION_IMAGES'):
                        expected.extend(['Three images','queue 1','queue 2'])
                        assert len(server.queued_images)==3 and not any(p.exists() for p in server.queued_images)
                    turns = {}
                    for line in logs[0].read_text().splitlines():
                        event = json.loads(line).get('payload', {})
                        if event.get('type') != 'item_completed' or event['item']['type'] != 'UserMessage':
                            continue
                        text = event['item']['content'][0]['text']
                        for marker in ('Active local task', 'Please review'):
                            if marker in text:
                                turns[marker] = event['turn_id']
                    assert turns['Active local task'] == turns['Please review']
                    print('Native client recorded guidance on the same turn')
                if settings.get('SOHUB_SESSION_IMAGES'):
                    assert not server.image.exists()
                    print(client, 'matched image bytes and private local copy removed')
                if settings.get('TEST_RENEWAL'):
                    expected.append('After renewal')
                    if settings.get('SOHUB_SESSION_SHARING'):
                        expected.append('Priority: "High"')
                        expected.append('Studio v1.2.3: "Mettre en production"')
                        assert len(getattr(server, 'peer_notices', [])) == 1, 'Expected exactly one private notice'
                assert len(set(server.references)) == len(server.references) == len(server.receipts)
                assert [value for key,body in zip(server.references,server.receipts)
                        for value in server.grouped.get(key,[body])] == expected
                assert not mux('capture-pane','-p','-t',other)
                print(client, len(expected), 'distinct model receipts, neighboring pane untouched')
                return
            if full:
                # The operator has left this window for the phone. Claude then draws no cursor.
                mux('send-keys','-t',target,'-H','1b','5b','4f')
                time.sleep(.3)
            # Derive the pin from this fixture's actual launch. Running Codex and Claude together
            # must never make a direct Claude process look like a child of the previous shell.
            shell_child = shell or (client == 'codex' and os.getenv('SOHUB_CODEX_BASH_CHILD') == '1')
            adapter_env = dict(os.environ, SOHUB_CODEX_BASH_CHILD='1' if shell_child else '0')
            with sp.Popen(['php','-d','display_errors=stderr','tests/terminal.php',name,target,client,exe,SAMPLE,str(logs[0]),LONG],
                          stdin=sp.PIPE,stdout=sp.PIPE,stderr=sp.PIPE if left else None,text=True,env=adapter_env) as adapter:
                def check(command,expected):
                    print(command,file=adapter.stdin,flush=True)
                    result=adapter.stdout.readline().strip()
                    assert result==expected,(client,command,result,expected,screen()[-420:])
                if incoming:
                    incoming['exercise'](client, root, server, adapter, check)
                    return
                if peer:
                    check('hub-queue','resumed')
                    for local in (True,False):
                        server.accepted.clear()
                        server.release.clear()
                        before=len(getattr(server,'peer_notices',[]))
                        if local:
                            mux('send-keys','-t',target,'-l','--','Hold a private local turn')
                            time.sleep(.35)
                            mux('send-keys','-t',target,'Enter')
                        else:
                            check('send','transmitted')
                        assert server.accepted.wait(6)
                        time.sleep(.65)
                        if client=='codex':
                            check('peer-submit','queued')
                            check('peer-resume','resumed')
                            check('peer-blocked','blocked')
                        else:
                            check('peer-submit','deferred')
                        assert len(getattr(server,'peer_notices',[]))==before
                        server.release.set()
                        if client=='claude':
                            time.sleep(1.2)
                            if not local: check('answer','sent')
                            check('peer-submit','transmitted')
                        until(lambda:len(getattr(server,'peer_notices',[]))==before+1,'private client receipt')
                        if not local and client=='codex': check('answer','sent')
                        check('peer-drain','idle')
                        assert len(server.peer_notices)==before+1 and not mux('capture-pane','-p','-t',other)
                    assert server.receipts==[SAMPLE]
                    print(client,'busy private notices after local and phone turns, separate audiences')
                    return
                if discovery:
                    check('hub-queue','resumed')
                    server.release.set()
                    modes = ('baseline','discovery') if discovery=='discovery' else ('discovery',)
                    for index,mode in enumerate(modes):
                        samples = []
                        for sample in range(20):
                            check(mode,'idle')
                            time.sleep((sample*7 % 20 + .5)*.3)
                            sent = time.monotonic_ns()
                            (root/'arrived').touch()
                            if mode == 'discovery':
                                adapter.stdin.write('!!!')
                                adapter.stdin.flush()
                            attempt = int(adapter.stdout.readline())
                            (root/'arrived').unlink()
                            samples.append((attempt-sent)/1e6)
                            assert samples[-1] > 0
                            until(lambda:len(server.receipts)==len(samples)+20*index,'receipt')
                            time.sleep(.9)
                            check('answer','sent')
                            check('answer','waiting')
                            check('ready','yes')
                        count = sum(x < 2000 for x in samples)
                        print(client,mode,'to first dispatch (ms)',list(map(round,samples)),count,'of 20 under 2s')
                        if mode == 'discovery':
                            assert count >= 19
                    assert server.receipts == [SAMPLE]*20*len(modes) and len(set(server.references)) == len(server.receipts)
                    return
                if latency:
                    check('hub-queue','resumed')
                    for kind,body in [('text',SAMPLE),('photos','Three images'),('guide','Please review')]:
                        server.release.clear()
                        server.accepted.clear()
                        mux('send-keys','-t',target,'-l','--','Hold a private local turn')
                        time.sleep(.35)
                        mux('send-keys','-t',target,'Enter')
                        assert server.accepted.wait(5)
                        until(lambda:'esc to interrupt' in screen(),'busy')
                        if kind == 'guide':
                            time.sleep(1.05)
                            mux('send-keys','-t',target,'-l','--','DRAFT')
                            until(lambda:'DRAFT' in screen(),'held guide')
                        check('hold-'+kind,'held')
                        start = time.monotonic()
                        if kind == 'guide':
                            assert 'DRAFT' in screen()
                            mux('send-keys','-t',target,*(['BSpace']*5))
                        else:
                            server.release.set()
                        check('release','transmitted')
                        elapsed = time.monotonic()-start
                        print(client,kind,'from release to transmission (ms)',round(elapsed*1000))
                        assert elapsed < 5, 'The six-second idle interval blocked an eligible message'
                        server.release.set()
                        until(lambda:server.receipts and server.receipts[-1]==body,'model receipt')
                        time.sleep(.9)
                        check('answer','sent')
                        check('answer','waiting')
                        check('ready','yes')
                    assert server.receipts == [SAMPLE,'Three images','Please review']
                    assert len(server.queued_images)==3 and not any(p.exists() for p in server.queued_images)
                    return
                if client == 'claude' and not full and not shell:
                    check('combined','combined')
                    print('One merged reply after delayed confirmation and compaction')
                if left:
                    # A text left in the terminal is put aside for the phone and comes back. A text being typed is not.
                    server.release.set()
                    editor=lambda: screen().split('❯')[-1]
                    check('ready','yes')
                    mux('send-keys','-t',target,'-l','--','Mon brouillon')
                    time.sleep(.5)
                    check('left-ready','no')
                    check('left','deferred')
                    time.sleep(6)
                    mux('send-keys','-t',target,'-l','--',' suite')
                    time.sleep(5)
                    check('left-ready','no')
                    time.sleep(10.5)
                    check('left-later','no')
                    check('left-ready','yes')
                    # Visiting history breaks continuous observation even when the draft is unchanged.
                    mux('copy-mode','-t',target)
                    check('left-ready','no')
                    mux('send-keys','-t',target,'-X','cancel')
                    check('left-ready','no')
                    time.sleep(11)
                    check('left-ready','yes')
                    assert 'Mon brouillon suite' in editor() and not server.receipts
                    check('left','transmitted')
                    time.sleep(1.5)
                    check('answer','sent')
                    until(lambda:'Mon brouillon suite' in editor(),'draft restored')
                    # The text came back: it is left alone again before the next one of the series.
                    check('left-ready','no')
                    time.sleep(11)
                    check('left-ready','yes')
                    check('left','transmitted')
                    time.sleep(1.5)
                    check('answer','sent')
                    until(lambda:'Mon brouillon suite' in editor(),'draft restored twice')
                    assert server.receipts == [SAMPLE,SAMPLE], server.receipts
                    # A second text would replace the one already put aside by the operator: leave both alone.
                    mux('send-keys','-t',target,'C-s')
                    until(lambda:'draft stashed' in screen(),'operator stash')
                    mux('send-keys','-t',target,'-l','--','Autre texte')
                    time.sleep(.5)
                    check('left-ready','no')
                    time.sleep(11)
                    check('left-ready','no')
                    assert 'Autre texte' in editor()
                    mux('send-keys','-t',target,'C-u')
                    time.sleep(.4)
                    # A terminal left in its history returns to the live screen.
                    mux('copy-mode','-t',target)
                    check('left-ready','no')
                    time.sleep(11)
                    check('left-ready','no')
                    assert mux('display-message','-p','-t',target,'#{pane_in_mode}') == '0'
                    check('left-ready','yes')
                    # A human viewer (isolated control client) protects even an unmoving history.
                    attached = lambda: mux('display-message','-p','-t',target,'#{session_attached}')
                    position = lambda: mux('display-message','-p','-t',target,
                                           '#{pane_in_mode}|#{copy_cursor_x}|#{copy_cursor_y}|#{scroll_position}|#{selection_present}')
                    mux('send-keys','-t',target,'-l','--','Unsent text')
                    until(lambda:'Unsent text' in editor(),'draft before scroll')
                    with sp.Popen(['tmux','-S',name+'/socket','-C','attach-session','-f','ignore-size,read-only',
                                   '-t','test'],cwd=work,env=env,stdin=sp.PIPE,stdout=sp.DEVNULL) as reader:
                        until(lambda:attached()=='1','reader joined')
                        mux('copy-mode','-t',target)
                        before = position()
                        mux('send-keys','-t',target,'-X','page-up')
                        scrolled = position()
                        assert scrolled != before
                        check('left-ready','no')
                        time.sleep(11)
                        check('left-ready','no')
                        check('watch-history','reading')
                        assert position()==scrolled
                        mux('send-keys','-t',target,'-X','begin-selection')
                        mux('send-keys','-t',target,'-X','cursor-down')
                        selection = position()
                        assert selection.endswith('|1')
                        reader.communicate(b'\n',timeout=5)
                    until(lambda:attached()=='0','reader left')
                    check('left-ready','no')
                    time.sleep(11)
                    check('left-ready','no')
                    assert position()==selection and 'Unsent text' in editor()
                    mux('send-keys','-t',target,'-X','clear-selection')
                    # No queued delivery. The idle monitor starts a new interval and recovers on its own.
                    for _ in range(6):
                        check('watch-history','reading')
                        time.sleep(10)
                    check('watch-history','reading')
                    check('watch-history','live')
                    check('left-ready','no')
                    assert 'Unsent text' in editor() and server.receipts == [SAMPLE,SAMPLE]
                    _, diagnostics = adapter.communicate(timeout=5)
                    assert adapter.returncode == 0
                    trace = []
                    for line in diagnostics.splitlines():
                        event = re.fullmatch(r'Terminal history [0-9]+ (live detached|history detached|history attached|'
                                             r'selection detached|automatic resumed)',line)
                        assert event, 'Unexpected terminal diagnostic'
                        trace.append(event[1])
                    assert trace[-5:]==['history attached','selection detached','history detached','automatic resumed','live detached'],trace
                    print(client,'active reader protected and unattended terminal recovered without a message')
                    print(client,'PASS draft, stash, selection, attached reader and content-free history transitions')
                    return
                check('ready','yes')
                check('state','idle')
                for pause, resume in [
                    (['copy-mode','-t',target], ['send-keys','-t',target,'-X','cancel']),
                    (['set-window-option','-t',target,'synchronize-panes','on'],
                     ['set-window-option','-t',target,'synchronize-panes','off'])
                ]:
                    mux(*pause)
                    check('observe','active')
                    check('state','paused')
                    check('live-grid','rendered')
                    check('cancel','failed')
                    check('offer','no')
                    check('ready','no')
                    check('send','deferred')
                    mux(*resume)
                    check('ready','yes')
                    assert '[SoHub' not in screen()
                if client=='codex':
                    check('mixed','withheld')
                    print(client,'mixed completion suppressed, exact notice retried and acknowledged')
                literal='[SoHub e65be464-0072-4f4a-9f48-1189c99c8b32] '+'x'*72
                mux('set-buffer','-b','pending','--',literal+'!')
                mux('paste-buffer','-b','pending','-p','-d','-t',target)
                until(lambda:'xxxx!' in screen(),'interrupted draft painted')
                time.sleep(.45)
                check('state','draft')
                check('interrupted','retained')
                assert '!' in screen()
                mux('send-keys','-t',target,'BSpace')
                time.sleep(.45)
                check('state','draft')
                check('recheck','preserved')
                assert '!' in screen()
                mux('send-keys','-t',target,'BSpace')
                time.sleep(.45)
                check('interrupted','cleared')
                check('ready','yes')
                assert 'e65be464-' not in screen()
                print(client,'verified interrupted paste cleared, local change retained, no submission')
                mux('send-keys','-t',target,'-l','--','[SoHub peer notice] Agent '+'x'*72+'!')
                time.sleep(.45)
                check('peer-interrupted','retained')
                assert '!' in screen()
                mux('send-keys','-t',target,'BSpace')
                time.sleep(.45)
                check('peer-restored','cleared')
                check('ready','yes')
                assert '[SoHub peer notice]' not in screen()
                print(client,'verified peer recovery, guidance blocked and local change retained')
                check('punctuation','checked')
                if client=='codex':
                    mux('send-keys','-t',target,'-l','--','/permissions')
                    time.sleep(.4)
                    mux('send-keys','-t',target,'Enter')
                    until(lambda:'Update Model Permissions' in screen(),'permission menu')
                    check('ready','no')
                    check('state','unknown')
                    check('send','deferred')
                    check('widget','none')
                    check('cancel','sent')
                    until(ready,'close menu')
                    print(client,'manual cancellation closed unknown menu, automatic refusal')
                mux('send-keys','-t',target,'-l','--','k')
                time.sleep(.45)
                mux('copy-mode','-t',target)
                check('preview','k')
                check('erase','failed')
                assert mux('display-message','-p','-t',target,'#{pane_in_mode}') == '1'
                mux('send-keys','-t',target,'-X','cancel')
                check('preview','k')
                mux('send-keys','-t',target,'BSpace','m')
                time.sleep(.35)
                check('erase','failed')
                check('preview','m')
                check('erase','cleared')
                check('erase','failed')
                check('ready','yes')
                print(client,'single character draft, equal-width change and replay refusal passed')
                mux('send-keys','-t',target,'-l','--','DRAFT')
                until(lambda:'DRAFT' in screen(),'draft')
                mux('send-keys','-t',target,'Home')
                time.sleep(.2)
                check('ready','no')
                check('send','deferred')
                check('state','draft')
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
                check('state','working')
                check('offer','yes' if client == 'codex' else 'no')
                if client == 'codex':
                    check('recover','resumed')
                check('answer','waiting')
                if client == 'claude':
                    check('send','deferred')
                    check('replay','deferred')
                if True:
                    time.sleep(1.05)
                    check('stale','deferred')
                    mux('send-keys','-t',target,'-l','--','DRAFT')
                    until(lambda:'DRAFT' in screen(),'busy draft')
                    check('offer','no')
                    check('guide','deferred')
                    check('send','deferred')
                    mux('send-keys','-t',target,*(['BSpace']*5))
                    until(lambda:'DRAFT' not in screen(),'clear draft')
                    if client == 'claude': until(lambda:'esc to interrupt' in screen(),'busy hint')
                    time.sleep(.25)
                    check('guide','transmitted')
                    check('replay','transmitted')
                    if client == 'codex': assert 'Please review' in screen()
                    print(client,'active guidance accepted, earlier turn and draft refused')
                server.release.set()
                until(lambda:'Guided result' in screen(),'reply')
                assert server.receipts == [SAMPLE,'Please review']
                assert not mux('capture-pane','-p','-t',other)
                time.sleep(.6)
                check('answer','sent')
                if client == 'claude': check('answer','sent')
                check('answer','waiting')
                check('ready','yes')
                check('batch','transmitted')
                check('replay','transmitted')
                until(lambda:'Five messages received' in screen(),'one native batch')
                time.sleep(.65)
                check('drop','lost')
                check('answer','sent')
                check('answer','waiting')
                check('ready','yes')
                assert not server.batch_image.exists()
                assert server.receipts == [SAMPLE,'Please review','Ordered batch']
                print(client,'five ordered messages, third image, one answer after receipt recovery')
                for command, text in [('oversize','a'*1024), ('command','/exit')]:
                    check(command,'transmitted')
                    until(lambda:len(server.texts)==1,'text file')
                    path, body = server.texts.pop()
                    assert body == text
                    time.sleep(1.2)
                    check('answer','sent')
                    check('ready','yes')
                    assert not path.exists(), 'The private text is removed after its turn'
                for command, reply in [('long',SECOND), ('send',REPLY)]:
                    check(command,'transmitted')
                    check('replay','transmitted')
                    until(lambda:reply.splitlines()[-1] in screen(),'successive reply')
                    time.sleep(.65)
                    check('drop','lost')
                    check('ready','no')
                    check('answer','sent')
                    check('answer','waiting')
                    check('ready','yes')
                expected = [SAMPLE,'Please review','Ordered batch'] + ['Text file']*2 + [ENCODED,SAMPLE]
                assert server.receipts == expected
                assert len(set(server.references)) == len(expected)
                if client == 'codex':
                    server.release.clear()
                    server.accepted.clear()
                    check('send','transmitted')
                    assert server.accepted.wait(5)
                    time.sleep(.5)
                    for command in ['photos', 'send', 'long']:
                        if command == 'long':
                            # This draft would hide the queue, so no paste is allowed.
                            mux('resize-window','-t',target,'-x','80','-y','24')
                            time.sleep(.45)
                            check('long','deferred')
                            check('retry-ready','no')
                            assert ready() and 'Queued follow-up inputs' in screen()
                            mux('resize-window','-t',target,'-x','120','-y','38')
                            time.sleep(.45)
                            check('retry-ready','yes')
                        check(command,'transmitted')
                        check('replay','transmitted')
                        check('answer','waiting')
                    check('hub-queue','resumed')
                    check('answer','waiting')
                    check('review-queue','unsupported')
                    check('review-queue','unsupported')
                    check('blocked','queue')
                    check('guide','deferred')
                    assert server.receipts == expected + [SAMPLE]
                    assert 'Queued follow-up inputs' in screen()
                    server.release.set()
                    expected += [SAMPLE, 'Three images', SAMPLE, ENCODED]
                    until(lambda:server.receipts == expected,'native order')
                    time.sleep(.65)
                    assert len(server.queued_images)==3
                    check('answer','sent')
                    assert all(p.exists() for p in server.queued_images)
                    check('drop','lost')
                    assert all(p.exists() for p in server.queued_images)
                    check('answer','sent')
                    assert not any(p.exists() for p in server.queued_images)
                    check('answer','sent')
                    check('answer','sent')
                    check('answer','waiting')
                    check('ready','yes')
                    check('native-queue','resumed')
                    assert len(set(server.references)) == len(expected)
                    print(client,'queued three inputs during a held reply with distinct ordered turns and private images')
                    # Queue during a local turn. No part of its answer can go to the phone.
                    def hold_local():
                        server.release.clear()
                        server.accepted.clear()
                        server.guided.clear()
                        mux('send-keys', '-t', target, '-l', '--', 'Hold a private local turn')
                        time.sleep(.35)
                        mux('send-keys', '-t', target, 'Enter')
                        assert server.accepted.wait(5)
                        time.sleep(.45)
                    hold_local()
                    mux('send-keys','-t',target,'-l','--','Unrelated local follow-up')
                    time.sleep(.4)
                    mux('send-keys','-t',target,'Tab')
                    until(lambda:'Queued follow-up inputs' in screen(),'unrelated local queue')
                    check('hub-queue','resumed')
                    check('blocked','queue')
                    check('native-queue','resumed')
                    check('offer','no')
                    check('send','deferred')
                    server.release.set()
                    until(lambda:'› Unrelated local follow-up' in screen(), 'local completion')
                    time.sleep(.5)
                    check('answer','waiting')
                    hold_local()
                    mux('resize-window','-t',target,'-x','80','-y','24')
                    time.sleep(1.05)
                    check('guide-photos', 'transmitted')
                    server.release.set()
                    expected += ['Three images']
                    until(lambda:server.receipts == expected,'guided photos')
                    time.sleep(.65)
                    assert len(server.queued_images) == 6 and all(p.exists() for p in server.queued_images[-3:])
                    check('answer','sent')
                    check('answer','waiting')
                    assert not any(p.exists() for p in server.queued_images)
                    mux('resize-window','-t',target,'-x','120','-y','38')
                    time.sleep(.5)
                    print(client,'verified active guidance with wrapped image paths')
                    hold_local()
                    burst = ['queue '+str(i) for i in range(10)]
                    for command in burst:
                        check(command,'transmitted')
                        check('replay','transmitted')
                        if command == burst[0]:
                            check('recover-queue','resumed')
                    check('answer','waiting')
                    assert server.receipts == expected
                    server.release.set()
                    expected += burst
                    until(lambda:server.receipts == expected,'burst order')
                    time.sleep(.7)
                    for _ in burst:
                        check('answer','sent')
                    check('answer','waiting')
                    check('ready','yes')
                    assert len(set(server.references)) == len(expected)
                    print(client,'queued ten messages before local completion, local answer excluded')
                    # The phone started the turn. Keyboard guidance makes its answer private.
                    # Hold the model there while two more explicit guides arrive from the phone.
                    server.release.clear()
                    server.accepted.clear()
                    server.guided.clear()
                    check('send','transmitted')
                    assert server.accepted.wait(5)
                    expected += [SAMPLE]
                    time.sleep(.45)
                    mux('send-keys','-t',target,'-l','--','Local contribution to the phone task')
                    time.sleep(.35)
                    mux('send-keys','-t',target,'Enter')
                    time.sleep(.5)
                    server.release.set()
                    assert server.guided.wait(5), screen()[-800:]
                    time.sleep(.5)
                    check('answer','waiting')
                    check('milestone','none')
                    check('stale','deferred')
                    mux('send-keys','-t',target,'-l','--','DRAFT')
                    until(lambda:'DRAFT' in screen(),'mixed draft')
                    check('guide','deferred')
                    assert 'DRAFT' in screen()
                    mux('send-keys','-t',target,*(['BSpace']*5))
                    until(lambda:'DRAFT' not in screen(),'clear mixed draft')
                    time.sleep(.35)
                    # Intervene on the original turn. A native follow-up would run on a different root.
                    check('guide-photos','transmitted')
                    check('replay','transmitted')
                    check('answer','waiting')
                    assert 'Queued follow-up inputs' not in screen()
                    check('queue-count','0')
                    assert server.receipts == expected
                    check('recover-mixed','resumed')
                    server.mixed.set()
                    expected += ['Three images']
                    until(lambda:server.receipts == expected,'mixed intervention')
                    time.sleep(.7)
                    roots = []
                    for line in logs[0].read_text().splitlines():
                        event = json.loads(line).get('payload', {})
                        if event.get('type') == 'item_completed' and event['item']['type'] == 'UserMessage':
                            roots.append(event['turn_id'])
                    assert len(roots) >= 3 and len(set(roots[-3:])) == 1, 'Expected one native turn'
                    check('confirm-mixed','confirmed')
                    check('answer','waiting')
                    check('milestone','withheld')
                    check('answer','waiting')
                    check('ready','yes')
                    assert not any(p.exists() for p in server.queued_images)
                    assert len(set(server.references)) == len(expected)
                    print(client,'mixed intervention with images joined the same root once, final answer withheld')
                if client == 'claude':
                    def hold():
                        server.release.clear()
                        server.accepted.clear()
                        mux('send-keys','-t',target,'-l','--','Hold a private local turn')
                        time.sleep(.4)
                        mux('send-keys','-t',target,'Enter')
                        assert server.accepted.wait(5), screen()[-900:]
                        until(lambda:'esc to interrupt' in screen(),'local work')
                        time.sleep(1.05)
                        check('guide-lost','transmitted')
                    # Taken back into the editor, then erased on the computer.
                    hold()
                    mux('send-keys','-t',target,'Up')
                    time.sleep(.5)
                    mux('send-keys','-t',target,'C-u')
                    time.sleep(.4)
                    check('answer','waiting')
                    check('milestone','withheld')
                    server.release.set()
                    time.sleep(1.5)
                    check('ready','yes')
                    check('send','transmitted')
                    time.sleep(1.5)
                    check('answer','sent')
                    # Escape puts the text back into the editor, with or without a record of the turn it had
                    # just started. It is a local draft from then on, and an answer never comes.
                    hold()
                    check('widget','none')
                    check('cancel','sent')
                    print(client,'manual cancellation sent during work, automatic refusal')
                    server.release.set()
                    time.sleep(2)
                    # Depending on the instant, Claude answers it in a turn of its own or gives the text back.
                    if 'Please review' in screen().split('❯')[-1]:
                        check('state','draft')
                        check('send','deferred')
                        mux('send-keys','-t',target,'C-u')
                        time.sleep(.5)
                    check('settle','settled')
                    check('ready','yes')
                    check('send','transmitted')
                    time.sleep(1.5)
                    check('answer','sent')
                    # The stopped input may have reached the model once. The two ordinary messages arrived once each.
                    added = server.receipts[len(expected):]
                    assert [item for item in added if item != 'Please review'] == [SAMPLE]*2 and added.count('Please review') <= 1, added
                    expected += added
                    print(client,'guidance taken back or interrupted never blocks the next message')
                if client == 'claude':
                    literal='[SoHub e65be464-0072-4f4a-9f48-1189c99c8b32] '+'Des mots '*30
                    for start in range(0,len(literal),150):
                        mux('set-buffer','-b','pending','--',literal[start:start+150])
                        mux('paste-buffer','-b','pending','-p','-d','-t',target)
                        time.sleep(.3)
                    check('interrupted-space','cleared')
                    check('ready','yes')
                    assert 'Des mots' not in screen().split('❯')[-1]
                    for command in ['spaced','spaced-next']:
                        check(command,'transmitted')
                        time.sleep(1.5)
                        check('answer','sent')
                        check('ready','yes')
                    print(client,'parts ending with a space recognized, submitted once or withdrawn')
                if client == 'claude':
                    check('older-relay','started')
                    check('ready','yes')
                    check('question','transmitted')
                    time.sleep(1.5)
                    check('answer','sent')
                    check('ready','yes')
                    print(client,'guidance through a relay started earlier, beginning with a question mark')
                # With the hub queue selected, defer before dispatch, then
                # receive one explicit ordered intervention in the active task.
                check('hub-queue','resumed')
                server.release.clear()
                server.accepted.clear()
                mux('send-keys','-t',target,'-l','--','Hold a private local turn')
                time.sleep(.4)
                mux('send-keys','-t',target,'Enter')
                assert server.accepted.wait(5)
                until(lambda:'esc to interrupt' in screen(),'held task')
                time.sleep(1.05)
                for _ in range(3):
                    check('offer','no')
                check('queue-count','0')
                mux('send-keys','-t',target,'-l','--','DRAFT')
                until(lambda:'DRAFT' in screen(),'existing draft')
                check('blocked','editor')
                check('guide','deferred')
                assert 'DRAFT' in screen()
                mux('send-keys','-t',target,*(['BSpace']*5))
                until(lambda:'DRAFT' not in screen() and 'esc to interrupt' in screen(),'operator cleared draft')
                time.sleep(.35)
                check('force-batch','transmitted')
                check('replay','transmitted')
                assert 'Queued follow-up inputs' not in screen()
                if client == 'codex' and 'Messages to be submitted' in screen():
                    check('review-queue','unconfirmed')
                check('hub-queue','resumed')
                check('replay','transmitted')
                server.release.set()
                expected += ['Forced batch']
                until(lambda:server.receipts == expected,'ordered forced batch')
                time.sleep(1.1)
                check('answer','sent')
                check('answer','waiting')
                check('ready','yes')
                assert not server.batch_image.exists()
                if client == 'codex':
                    users = [json.loads(row).get('payload', {}) for row in logs[0].read_text().splitlines()]
                    roots = [event['turn_id'] for event in users if event.get('type') == 'item_completed'
                             and event['item']['type'] == 'UserMessage']
                    assert roots[-1] == roots[-2], 'The intervention must join the held root'
                print(client,'four ordered messages with image, draft protected, one intervention across driver restart')
                print('race',file=adapter.stdin,flush=True)
                until(lambda:'Racing draft' in screen(),'concurrent paste')
                mux('send-keys','-t',target,'-l','--','RACE')
                assert adapter.stdout.readline().strip()=='unknown'
                check('replay','unknown')
                assert 'RACE' in screen() and server.receipts == expected
                assert not mux('capture-pane','-p','-t',other)
                if client == 'codex' and os.getenv('SOHUB_CODEX_BASH_CHILD') == '1':
                    check('current', 'yes')
                    leader = mux('display-message', '-p', '-t', target, '#{pane_pid}')
                    child = int(Path('/proc', leader, 'stat').read_text().split()[7])
                    assert child != int(leader) and Path('/proc', str(child), 'exe').resolve() == Path(exe).resolve()
                    os.kill(child, 15)
                    until(lambda: mux('display-message', '-p', '-t', target, '#{pane_current_command}') == 'bash', 'shell')
                    check('current', 'no')
                    assert mux('capture-pane', '-p', '-t', other) == ''
                    print('Exited child no longer writable')
                print(client,'PASS draft, command, busy, three turns, multiline UTF-8, reply retry, replay and concurrent typing')
        finally:

            server.release.set()
            server.mixed.set()
            # Closing the private server signals its clients asynchronously. A client
            # can still be writing its final settings when TemporaryDirectory exits.
            # Observe only the disposable panes. Never signal a PID by number.
            children = []
            try:
                for pid in mux('list-panes','-a','-F','#{pane_pid}',check=False).splitlines():
                    try:
                        children.append(os.pidfd_open(int(pid)))
                    except ProcessLookupError:
                        pass
                mux('kill-server',check=False)
                server.shutdown()
                deadline = time.monotonic() + 5
                for fd in children:
                    poll = select.poll()
                    poll.register(fd, select.POLLIN)
                    if not poll.poll(max(0, int((deadline-time.monotonic()) * 1000))):
                        raise RuntimeError('Test terminal client did not exit')
            finally:
                for fd in children:
                    os.close(fd)
if __name__ == '__main__':
    if len(sys.argv) < 2 or not all(c in ('codex', 'codex-wrap', 'claude', 'claude-full', 'claude-left', 'claude-shell',
                                        'codex-latency', 'claude-latency', 'codex-discovery', 'claude-discovery',
                                        'codex-peer','claude-peer','codex-wake', 'claude-wake', 'codex-incoming', 'claude-incoming') for c in sys.argv[1:]):
        sys.exit('Usage: python3 -IB tests/terminal.py codex [codex-wrap] [claude] [claude-full] [claude-left] [claude-shell] '
                 '[codex-latency] [claude-latency] [codex-discovery] [claude-discovery] [codex-wake] [claude-wake] '
                 '[codex-incoming] [claude-incoming] [codex-peer] [claude-peer]')
    interruptible()
    for client in sys.argv[1:]:
        probe(client.partition('-')[0], full=client in ('claude-full', 'claude-left'), left=client == 'claude-left',
              incoming=client.endswith('-incoming'), peer=client.endswith('-peer'),
              shell=client == 'claude-shell', latency=client.endswith('-latency'),
              wrap_only=client == 'codex-wrap',
              discovery=client.partition('-')[2] if client.endswith(('-discovery','-wake')) else False)
