# @author Florent HAZARD <f.hazard@sowapps.com>
from contextlib import redirect_stderr
import io
import json
import os
from pathlib import Path
import runpy
import subprocess as sp
import sys
import tempfile
import tomllib
from unittest.mock import patch

policy = runpy.run_path(str(Path(__file__).resolve().parents[1]/'scripts/dev/mcp-policy.py'))
reads = {'sohub_message', 'sohub_photo', 'sohub_captures'}
assert set(policy['APPROVED']) == reads | {
    'sohub_status', 'sohub_route', 'sohub_start', 'sohub_post', 'sohub_plan',
    'sohub_question', 'sohub_resolve', 'sohub_peers', 'sohub_peer_send'}
for client in ('claude','codex'):
    content = policy['render'](client)
    check = policy['matches']
    assert check(client, content)
    assert not check(client, content.replace('sohub_plan','*'))
    assert not check(client, content.replace('sohub_route','sohub_status'))
    assert not check(client, content.replace('sohub_session','other').replace('sohub-session','other'))
print('Exact SoHub tool list verified on both clients. Wildcard, other server and duplicates refused.')

with tempfile.TemporaryDirectory() as isolated:
    env = dict(os.environ, HOME=isolated, CODEX_HOME=isolated, CLAUDE_CONFIG_DIR=isolated)
    for client, filename in [('codex','config.toml'),('claude','settings.json')]:
        path = Path(isolated,filename)

        def admin(mode, data='', success=True):
            before = path.read_bytes() if path.exists() else None
            result = sp.run([sys.executable,'-IB',policy['__file__'],mode,client], input=data, capture_output=True,
                            text=True, timeout=6, env=env)
            assert (result.returncode == 0) == success, (mode,client)
            assert before == (path.read_bytes() if path.exists() else None)
            assert 'private-value' not in result.stderr+result.stdout
            return result.stdout

        admin('inspect-all',success=False)
        full = admin('render-all')
        admin('check-all',full)
        admin('check-all',full.ljust(65537)+'[mcp_servers.other]\n',False)
        admin('check',full,False)
        admin('check-all',policy['render'](client),False)
        admin('check-all',full.replace('sohub_tasks','*'),False)
        admin('check-all',full.replace('sohub_task_update','sohub_tasks'),False)
        admin('check-all',full.replace('sohub_session','other').replace('sohub-session','other'),False)
        parse = tomllib.loads if client == 'codex' else json.loads
        if client == 'codex':
            server = parse(full)['mcp_servers']['sohub_session']
            assert server['args'] == policy['BRIDGE_ARGS'] and server['command'] == sys.executable
            assert set(server['tools']) == set(server['enabled_tools']) == set(policy['TOOLS'])
            conflicts = ['[mcp_servers.sohub_session]\ndisabled_tools = ["sohub_tasks"]',
                         '[mcp_servers.sohub_session.tools.sohub_task_update]\napproval_mode = "prompt"']
        else:
            assert parse(full)['permissions']['allow'] == policy['CLAUDE']
            conflicts = [json.dumps({'permissions':{rule:['mcp__sohub-session__sohub_task*']}})
                         for rule in ('deny','ask')]
            admin('check-all', '{"permissions":{},'+full[1:], False)
        assert not path.exists()
        path.write_text(full)
        assert 'Stored rules' in admin('inspect-all')
        for conflict in conflicts:
            remaining = policy['stored'](client,[parse(full),parse(conflict)])
            assert 'sohub_task_update' not in remaining or 'sohub_tasks' not in remaining
            path.write_text(conflict)
            assert not admin('render-all',success=False)
            assert not admin('inspect-all',success=False)
        path.write_text('broken private-value')
        assert not admin('render-all',success=False)
print('Full named opt-in material, no file mutation, refusal precedence and separate storage check passed.')

permissions = runpy.run_path(str(Path(policy['ROOT'])/'scripts/dev/adp.py'))['mcp_permissions']


def diagnostic(client, argv=None):
    log = io.StringIO()
    with redirect_stderr(log):
        options = permissions(client, argv)
    return options, log.getvalue()


with tempfile.TemporaryDirectory() as directory, patch.dict(os.environ, CODEX_HOME=directory,
                                                            CLAUDE_CONFIG_DIR=directory):
    toml = Path(directory,'config.toml')
    settings = Path(directory,'settings.json')
    for client in ('claude','codex'):
        options, _ = diagnostic(client)
        for name in reads:
            assert name in str(options) and name in policy['render'](client)
    toml.write_text('[mcp_servers.sohub_session.tools.sohub_message]\napproval_mode = "prompt"\n')
    settings.write_text(json.dumps({'permissions': {'ask': ['mcp__sohub-session__sohub_message']}}))
    for client in ('claude','codex'):
        options, _ = diagnostic(client)
        assert 'sohub_message' not in str(options) and 'sohub_photo' in str(options)
    settings.write_text('{}')
    toml.write_text('[mcp_servers.sohub_session]\ndefault_tools_approval_mode = "prompt"\n')
    options, message = diagnostic('codex')
    assert not options and 'sohub_plan' in message
    toml.write_text('[mcp_servers.sohub_session]\ncommand = "another"\n')
    assert not diagnostic('codex')[0]
    toml.write_text('[mcp_servers.sohub_session]\nenabled = false\n')
    assert not diagnostic('codex')[0]
    toml.write_text('[mcp_servers.sohub_session]\ndisabled_tools = ["sohub_plan"]\n')
    options, message = diagnostic('codex')
    assert 'sohub_plan' in message and 'sohub_question' not in message
    assert len(options) == 2 * (len(policy['APPROVED']) - 1)
    assert 'sohub_plan' not in str(options) and 'sohub_question' in str(options)
    assert 'default_tools_approval_mode' not in str(options)
    for tool in set(policy['TOOLS']) - set(policy['APPROVED']):
        for client in ('claude','codex'):
            assert tool not in str(diagnostic(client)[0]) and tool not in policy['render'](client)
    settings.write_text(json.dumps({'permissions':{'ask':['mcp__sohub-session__sohub_plan'],
                                                 'deny':['mcp__other','mcp__sohub-session__sohub_peer_*']}}))
    options, message = diagnostic('claude')
    assert 'sohub_plan' in message and 'sohub_peer_send' in message and 'sohub_question' not in message
    assert 'mcp__sohub-session__sohub_plan' not in options and 'mcp__sohub-session__sohub_question' in options
    for rule in ('mcp__sohub-session','mcp__sohub-session__*'):
        settings.write_text(json.dumps({'permissions':{'deny':[rule]}}))
        assert not diagnostic('claude')[0]
    settings.write_text('{"permissions":{"deny":["mcp__sohub-session"],"deny":[]}}')
    assert not diagnostic('claude')[0]
    for client, file in (('claude',settings),('codex',toml)):
        file.write_text('broken private value')
        options, message = diagnostic(client)
        assert not options and 'Cannot verify' in message and 'private' not in message
        file.write_text('{}' if client == 'claude' else '')


def missing(command, **kwargs):
    assert command == [sys.executable,'-IB',str(policy['BRIDGE'])]
    methods = [json.loads(line)['method'] for line in kwargs['input'].splitlines()]
    assert methods == ['initialize','notifications/initialized','tools/list'] and kwargs['timeout'] <= 3
    hello = dict(id=1,result=dict(serverInfo=dict(name='sohub-session')))
    wrong = dict(id=2,result=dict(tools=[]))
    return sp.CompletedProcess(command,0,json.dumps(hello)+'\n'+json.dumps(wrong)+'\n')


with patch.object(sp,'run',missing):
    assert not diagnostic('codex')[0]
with patch.object(sp,'run',side_effect=sp.TimeoutExpired('private',3)):
    options, message = diagnostic('claude')
    assert not options and 'private' not in message
print('Local refusals, malformed settings, incomplete bridge and timeouts preserve normal client approvals.')
