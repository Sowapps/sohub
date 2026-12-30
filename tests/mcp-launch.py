# @author Florent HAZARD <f.hazard@sowapps.com>
"""Exercise scoped launch permissions in private native terminals against loopback models."""
from contextlib import redirect_stderr
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
import io
import json
import os
from pathlib import Path
import runpy
import shlex
import shutil
import subprocess as sp
import sys
import tempfile
import threading
import time
import tomllib
from unittest.mock import patch
import uuid

HERE = Path(__file__).resolve()
DEV = HERE.parents[1]/'scripts/dev'
ADP = runpy.run_path(str(DEV/'adp.py'))
PLAN = dict(plan=dict(key='K', version=1, title='Fixture', duration='1 h', progress='0',
                      lots=[dict(name='A', result='B', duration='1 h')]))
QUESTION = dict(message='Local question', form=[dict(id='note', label='Note', kind='text', required=False)])


def fake_bridge(label):
    """Use the real MCP protocol and builders. Replace the entire outbound adapter."""
    bridge = runpy.run_path(str(DEV/'sohub-mcp.py'))

    def record(argv, body):
        result = label+'-'+argv[0]
        with (Path.home()/'calls').open('a') as log:
            print(result, file=log)
        return 0, 'receipt-'+result

    with patch.dict(bridge['handle'].__globals__, run=record):
        bridge['serve'](sys.stdin.buffer, sys.stdout.buffer)


class Model(BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def do_POST(self):
        data = json.loads(self.rfile.read(int(self.headers['Content-Length'])))
        if not self.path.startswith(('/v1/messages', '/v1/responses')) or not data.get('tools'):
            return self.send_error(404)
        codex = self.path.startswith('/v1/responses')
        history = json.dumps(data.get('input', data.get('messages')))
        own = 'sohub_session' if codex else 'sohub-session'
        if codex:
            self.server.tools = {k.get('name'):[v['name'] for v in k.get('tools',[])]
                                 for k in data['tools'] if k.get('name') in ('mcp__sohub_session','mcp__other')}
        else:
            self.server.tools = [k['name'] for k in data['tools'] if k['name'].startswith('mcp__')]
        # Supply a finite sequence of calls for the permission lifetime exercise.
        if hasattr(self.server, 'prompts'):
            if not self.server.prompts:
                return self.send_error(400)
            prompt = self.server.prompts.pop(0)
            verb = prompt.removeprefix('other:')
            server, tool, payload, index = 'other', 'sohub_'+verb, PLAN if verb=='plan' else QUESTION, len(self.server.prompts)
        elif 'receipt-own-question' in history:
            server, tool, payload, index = 'other', 'sohub_plan', PLAN, 3
        elif 'receipt-own-plan' in history:
            server, tool, payload, index = own, 'sohub_question', QUESTION, 2
        else:
            server, tool, payload, index = own, 'sohub_plan', PLAN, 1
        args = dict(contact=str(uuid.uuid4()), request=str(uuid.uuid4()), expires_at='2030-01-01T00:00:00Z', **payload)
        if hasattr(self.server, 'task_id'):
            server = 'other' if prompt.startswith('other:') else own
            if verb == 'tasks':
                args = dict(contact=self.server.contact, task_id=self.server.task_id)
            elif verb == 'task_update':
                args = dict(contact=self.server.contact, task_id=self.server.task_id,
                            request=str(uuid.uuid4()), expires_at=time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime(time.time()+120)),
                            state='running', expected_revision=1)
        name = 'mcp__'+server+'__'+tool
        tag = str(index)
        if codex:
            item = dict(id='fc_'+tag, type='function_call', namespace='mcp__'+server, name=tool,
                        call_id='call_'+tag, arguments=json.dumps(args))
            if tool == 'sohub_done':
                item = dict(id='msg_'+tag, type='message', role='assistant', status='completed',
                            content=[dict(type='output_text',text='Fixture complete',annotations=[])])
            response = dict(id='resp_'+tag, object='response')
            events = [
                dict(type='response.created', response=dict(response, status='in_progress', output=[])),
                dict(type='response.output_item.done', output_index=0, item=item),
                dict(type='response.completed', response=dict(response, status='completed', output=[item]))]
        else:
            events = [
                dict(type='message_start', message=dict(id='msg_'+tag, type='message', role='assistant', content=[],
                     model=data['model'], stop_reason=None, stop_sequence=None, usage=dict(input_tokens=10, output_tokens=0))),
                dict(type='content_block_start', index=0, content_block=dict(type='tool_use', id='toolu_'+tag, name=name, input={})),
                dict(type='content_block_delta', index=0, delta=dict(type='input_json_delta', partial_json=json.dumps(args))),
                dict(type='content_block_stop', index=0),
                dict(type='message_delta', delta=dict(stop_reason='tool_use', stop_sequence=None), usage=dict(output_tokens=4)),
                dict(type='message_stop')]
        self.send_response(200)
        self.send_header('Content-Type','text/event-stream')
        self.end_headers()
        for event in events:
            self.wfile.write(('event: '+event['type']+'\ndata: '+json.dumps(event)+'\n\n').encode())


def command(client, root, work, url, explicit, tasks=None):
    """Use the launcher's options with fresh threads and two harmless stdio bridges."""
    args = ['-IB', str(HERE)]
    other = dict(command=sys.executable, args=[*args,'other'])
    if tasks == 'all':
        policy = runpy.run_path(str(DEV/'mcp-policy.py'))
        fragment = policy['render'](client, complete=True)
    with patch.dict(ADP['codex_command'].__globals__, mcp_server=lambda:(sys.executable,[*args,'own'])):
        if client == 'codex':
            cfg = root/'.codex'
            # Even with CLI overrides, Codex must be able to parse the stored transport
            # before it can persist a tool decision across launches.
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
            if tasks in ('stored','launcher'):
                # Exercise a client started before automatic per-tool approvals.
                if tasks == 'stored':
                    with (cfg/'config.toml').open('a') as config:
                        config.write(f"""
[mcp_servers.sohub_session]
command = {json.dumps(sys.executable)}
args = {json.dumps([*args,'own'])}
""")
                with patch.dict(ADP['codex_command'].__globals__, mcp_permissions=lambda _: []):
                    return [shutil.which(client),'--no-daemon',*ADP['codex_command']('unused')[2:-1]]
            with (cfg/'config.toml').open('a') as config:
                config.write(f"""
[mcp_servers.other]
command = {json.dumps(other['command'])}
args = {json.dumps(other['args'])}
""")
                if tasks == 'all':
                    # Preserve a local denial even when the fragment lists every tool.
                    section = '[mcp_servers.sohub_session]'
                    assert fragment.count(section) == 1
                    config.write(fragment.replace(section, section+'\ndisabled_tools = ["sohub_peer_send"]'))
                else:
                    config.write(f"""
[mcp_servers.sohub_session]
command = {json.dumps(sys.executable)}
enabled_tools = ["sohub_plan", "sohub_question", "sohub_peer_send"]
disabled_tools = ["sohub_peer_send"]
""")
            if explicit:
                with (cfg/'config.toml').open('a') as config:
                    config.write('\n[mcp_servers.sohub_session.tools.sohub_plan]\napproval_mode = "prompt"\n')
            launch = [shutil.which(client),'--no-daemon',*ADP['codex_command']('unused')[2:-1]]
            if tasks == 'all':
                # The launcher checks the real transport. Substitute the fixture in
                # the stored copy too, before any native client can read it.
                path = cfg/'config.toml'
                content = path.read_text().replace(json.dumps(policy['BRIDGE_ARGS']),json.dumps([*args,'own']))
                server = tomllib.loads(content)['mcp_servers']['sohub_session']
                assert server['command']==sys.executable and server['args']==[*args,'own']
                path.write_text(content)
            return launch
        cfg = root/'.claude'
        cfg.mkdir()
        (cfg/'.claude.json').write_text(json.dumps({'hasCompletedOnboarding':True,'theme':'dark',
                                                    'lastOnboardingVersion':'2.1.358'}))
        settings = json.loads(fragment) if tasks=='all' else {'permissions':{}}
        settings['permissions']['deny'] = ['mcp__sohub-session__sohub_peer_send']
        (cfg/'settings.json').write_text(json.dumps(settings))
        profile = root/'claude-lead.json'
        profile.write_text(json.dumps(dict(thread=str(uuid.uuid4()), model='sonnet', effort='high')))
        profile.chmod(0o600)
        launch = ADP['claude_terminal'](root, json.loads(profile.read_text())['thread'])
        pos = launch.index('--mcp-config')+1
        config = json.loads(launch[pos])
        config['mcpServers']['other'] = other
        launch[pos] = json.dumps(config)
        pos = launch.index('--resume')
        del launch[pos:pos+2]
        return [*launch, '--strict-mcp-config', '--permission-mode', 'manual']


def start(pane, mux, work):
    setup = set()
    time.sleep(2.4)
    deadline = time.monotonic()+20
    while time.monotonic() < deadline:
        screen = mux('capture-pane','-p','-t',pane)
        if ('folder' not in setup and 'Yes, I trust this folder' in screen
              and str(work) in (row.strip() for row in screen.splitlines())):
            setup.add('folder')
            mux('send-keys','-t',pane,'Down','Enter')
            time.sleep(2)
        elif 'fixture' not in setup and 'Do you want to use this API key?' in screen and 'local-only' in screen:
            setup.add('fixture')
            mux('send-keys','-t',pane,'Up','Enter')
            time.sleep(2)
        elif ('› Ask Codex' in screen or ('❯' in screen and 'Claude Code' in screen
              and 'trust this folder' not in screen and 'API key?' not in screen)):
            mux('send-keys','-t',pane,'Test local permissions')
            time.sleep(.35)
            mux('send-keys','-t',pane,'Enter')
            return
        time.sleep(.15)
    raise RuntimeError('Client did not become ready in the fixture',sorted(setup),
                       'trust this folder' in screen, 'API key?' in screen, 'Claude Code' in screen)


def check_tools(client, tools, complete=False):
    names = set(runpy.run_path(str(DEV/'mcp-policy.py'))['TOOLS'])
    allowed = names-{'sohub_peer_send'}
    if client == 'codex':
        expected = allowed if complete else {'sohub_plan','sohub_question'}
        assert set(tools['mcp__sohub_session']) == expected, tools
        assert set(tools['mcp__other']) == names
    else:
        expected = {'mcp__sohub-session__'+v for v in allowed} | {'mcp__other__'+v for v in names}
        assert set(tools) == expected, tools


def probe(client, explicit=False, scope=False, tasks=None):
    with tempfile.TemporaryDirectory(prefix='sohub-mcp-') as name, ThreadingHTTPServer(('127.0.0.1',0),Model) as model:
        root = Path(name)
        work = root/'test'
        work.mkdir()
        url = 'http://127.0.0.1:'+str(model.server_port)
        env = dict(HOME=name, PATH='/usr/local/bin:/usr/bin:/bin', TERM='xterm-256color', LANG='C.UTF-8',
                   TMPDIR=name, DISABLE_AUTOUPDATER='1', DISABLE_TELEMETRY='1', CLAUDE_CODE_DISABLE_NONESSENTIAL_TRAFFIC='1',
                   OTEL_SDK_DISABLED='true', HTTPS_PROXY='http://127.0.0.1:1', HTTP_PROXY='http://127.0.0.1:1',
                   NO_PROXY='localhost,127.0.0.1', CLAUDE_CONFIG_DIR=name+'/.claude', CODEX_HOME=name+'/.codex',
                   ANTHROPIC_API_KEY='local-only', ANTHROPIC_BASE_URL=url, ENABLE_TOOL_SEARCH='false')
        sp.run(['git','-c','init.templateDir=','init','-q',str(work)], env=env, check=True, timeout=5)
        diagnostic = io.StringIO()
        homes = {key:env[key] for key in ('HOME','CLAUDE_CONFIG_DIR','CODEX_HOME')}
        with patch.dict(os.environ,homes), redirect_stderr(diagnostic):
            launch = command(client, root, work, url, explicit, tasks)
        assert tasks in ('stored','launcher') or 'sohub_peer_send' in diagnostic.getvalue()
        assert ('sohub_plan' in diagnostic.getvalue()) == explicit
        assert 'sohub_question' not in diagnostic.getvalue()
        if client == 'claude':
            assert 'mcp__sohub-session__sohub_peer_send' not in launch

        def mux(*args, check=True):
            return sp.run(['tmux','-S',name+'/socket','-f','/dev/null',*args], cwd=work, env=env, capture_output=True,
                          text=True, timeout=5, check=check).stdout.strip()

        threading.Thread(target=model.serve_forever, daemon=True).start()
        model.tools = []
        try:
            if tasks:
                model.contact = str(uuid.uuid4())
                model.task_id = str(uuid.uuid4())
            if scope or tasks:
                exercise = runpy.run_path(str(HERE.with_name('permission-scope.py')))['exercise']
                exercise(client,root,launch,model,mux,start,tasks)
                if tasks == 'all':
                    check_tools(client,model.tools,complete=True)
                    print(client,'verified stored approvals, restart, explicit denial and unrelated server prompt.')
                return
            pane = mux('new-session','-dP','-F','#{pane_id}','-x','135','-y','38','exec '+shlex.join(launch))
            calls = root/'calls'
            start(pane, mux, work)
            deadline = time.monotonic()+14
            while time.monotonic() < deadline:
                screen = mux('capture-pane','-p','-t',pane)
                if explicit:
                    assert not calls.exists(), 'Client-specific plan prompt was replaced'
                    if 'Allow the sohub_session MCP server to run tool "sohub_plan"?' in screen:
                        print('codex kept the explicit per-tool prompt.')
                        return
                if calls.exists() and 'other-' in calls.read_text():
                    raise AssertionError('Unrelated server received permission')
                if ('Allow the other MCP server to run tool "sohub_plan"?' in screen
                        or 'other — Sohub Plan Tool:' in screen and 'Do you want to proceed?' in screen):
                    assert calls.read_text().splitlines() == ['own-plan','own-question']
                    check_tools(client,model.tools)
                    print(client, 'passed. Plan, question, explicit denial and unrelated server prompt.')
                    return
                time.sleep(.15)
            raise RuntimeError(str(model.tools)+' '+(calls.read_text() if calls.exists() else 'no calls')+' '+screen[-1400:])
        finally:
            mux('kill-server',check=False)
            model.shutdown()


if __name__ == '__main__':
    if sys.argv[1:] in (['own'],['other']):
        fake_bridge(sys.argv[1])
    elif sys.argv[1:]==['all']:
        for name in ('codex','claude'):
            probe(name,tasks='all')
    elif sys.argv[1:]==['tasks','codex']:
        for mode in ('stored','launcher'):
            probe('codex',tasks=mode)
    elif sys.argv[1:2]==['scope']:
        for name in sys.argv[2:] or ['codex','claude']:
            assert name in ('codex','claude')
            probe(name,scope=True)
    else:
        for name in sys.argv[1:] or ['codex','claude']:
            assert name in ('codex','claude')
            probe(name)
            if name == "codex": probe(name, explicit=True)
