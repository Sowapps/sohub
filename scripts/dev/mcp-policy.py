#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""One contract for launch options and isolated administrator fragments."""
import ast
from fnmatch import fnmatchcase
import json
import os
from pathlib import Path
import stat
import subprocess as sp
import sys
import tomllib

# Keep in-memory reads separate from file downloads and task mutations.
MOBILE_READS = ('sohub_message', 'sohub_photo', 'sohub_captures')
APPROVED = sorted(('sohub_status', 'sohub_route', 'sohub_start', 'sohub_post', 'sohub_plan',
                   'sohub_question', 'sohub_resolve', 'sohub_peers', 'sohub_peer_send', *MOBILE_READS))
TOOLS = sorted([*APPROVED, 'sohub_reception', 'sohub_file', 'sohub_declare', 'sohub_tasks', 'sohub_task_update',
                'sohub_reactions', 'sohub_react'])
CLAUDE = ['mcp__sohub-session__'+name for name in TOOLS]
ROOT = Path(__file__).resolve().parents[2]
BRIDGE = ROOT/'scripts/dev/sohub-mcp.py'
BRIDGE_ARGS = ['-IB',str(BRIDGE)]


def check_contract():
    source = Path(__file__).with_name('sohub-mcp.py')
    if source.resolve() != source.absolute():
        raise ValueError('Unexpected bridge path')
    module = ast.parse(source.read_text())
    table, = [node.value for node in module.body if isinstance(node, ast.Assign)
              and getattr(node.targets[0], 'id', None) == 'TOOLS']
    if sorted(key.value for key in table.keys) != TOOLS:
        raise ValueError('Review the changed tool list before distribution')


def probe():
    """Check the local executable and runtime inventory without invoking a tool."""
    check_contract()
    messages = [
        dict(id=1, method='initialize', params=dict(protocolVersion='2025-06-18', capabilities={},
                                                   clientInfo=dict(name='sohub-check', version='1'))),
        dict(method='notifications/initialized'),
        dict(id=2, method='tools/list', params={})]
    request = ''.join(json.dumps(dict(jsonrpc='2.0', **msg))+'\n' for msg in messages)
    job = sp.run([sys.executable,*BRIDGE_ARGS], input=request, capture_output=True,
                 text=True, timeout=3, check=True)
    hello, inventory = map(json.loads,job.stdout.splitlines())
    if (hello['id'] != 1 or hello['result']['serverInfo']['name'] != 'sohub-session'
            or inventory['id'] != 2 or inventory['result'].get('nextCursor')
            or sorted(item['name'] for item in inventory['result']['tools']) != TOOLS):
        raise ValueError('Unexpected bridge response')


def distinct(items):
    values = dict(items)
    if len(values) != len(items):
        raise ValueError('Duplicate setting')
    return values


def settings(client):
    """Read each local layer separately. A conflict at any level deserves review."""
    if client == 'codex':
        home = Path(os.environ.get('CODEX_HOME',Path.home()/'.codex'))
        files = [Path('/etc/codex/config.toml'), home/'config.toml', ROOT/'.codex/config.toml']
        parse = tomllib.loads
    elif client == 'claude':
        home = Path(os.environ.get('CLAUDE_CONFIG_DIR',Path.home()/'.claude'))
        files = [Path('/etc/claude-code/managed-settings.json'),home/'settings.json',
                 ROOT/'.claude/settings.json', ROOT/'.claude/settings.local.json']
        parse = lambda value: json.loads(value,object_pairs_hook=distinct)
    else:
        raise ValueError('Unsupported client')
    for path in files:
        try:
            info = path.stat()
        except FileNotFoundError:
            continue
        if not stat.S_ISREG(info.st_mode) or info.st_size > 1048576:
            raise ValueError('Cannot check settings')
        yield parse(path.read_text())


def names(items):
    if not isinstance(items,list) or not all(isinstance(item,str) for item in items):
        raise ValueError('Unexpected filter')
    return set(items)


def restrictions(client, layers):
    limited = set()
    for layer in layers:
        if client == 'codex':
            server = layer.get('mcp_servers',{}).get('sohub_session',{})
            if (server.get('enabled',True) is not True
                    or server.get('default_tools_approval_mode','approve') != 'approve'
                    or 'url' in server or server.get('command',sys.executable) != sys.executable
                    or server.get('args',BRIDGE_ARGS) != BRIDGE_ARGS):
                limited.update(TOOLS)
            limited.update(set(TOOLS)-names(server.get('enabled_tools',TOOLS)))
            limited.update(set(TOOLS) & names(server.get('disabled_tools',[])))
            tools = server.get('tools',{})
            limited.update(name for name in TOOLS
                           if tools.get(name,{}).get('approval_mode','approve') != 'approve')
        else:
            permissions = layer.get('permissions',{})
            if (layer.get('allowManagedPermissionRulesOnly') or layer.get('allowManagedMcpServersOnly')
                    or 'sohub-session' in names(layer.get('disabledMcpServers',[]))
                    or any(item.get('serverName') == 'sohub-session' for item in layer.get('deniedMcpServers',[]))):
                limited.update(TOOLS)
            for rule in names(permissions.get('ask',[])) | names(permissions.get('deny',[])):
                limited.update(name for name,key in zip(TOOLS,CLAUDE)
                               if rule == 'mcp__sohub-session' or fnmatchcase(key,rule))
    return limited


def launched(client, argv, options):
    """Compare the live client's arguments with the narrow supervisor invocation."""
    if not options or '--' in argv:
        return False
    if client == 'codex':
        prefix = 'mcp_servers.sohub_session.'
        expected = [prefix+'command='+json.dumps(sys.executable),prefix+'args='+json.dumps(BRIDGE_ARGS),
                    prefix+'tool_timeout_sec=180', *options[1::2]]
        found = [value for flag,value in zip(argv,argv[1:])
                 if flag in ('-c','--config') and value.startswith('mcp_servers')]
        return expected == found and not any(arg.startswith(('-cmcp_servers','--config=','--profile','-p'))
                                             for arg in argv)
    if (argv.count('--mcp-config') != 1 or argv.count('--allowedTools') != 1
            or any(arg.startswith(('--disallowed','--allowed-tools','--settings','--permission-mode',
                                   '--dangerously-skip','--tools','--mcp-config=','--allowedTools=')) for arg in argv)):
        return False
    pos = argv.index('--mcp-config')+1
    expected = {'mcpServers':{'sohub-session':{'type':'stdio','command':sys.executable,'args':BRIDGE_ARGS}}}
    if pos == len(argv) or json.loads(argv[pos],object_pairs_hook=distinct) != expected:
        return False
    start = argv.index('--allowedTools')
    stop = next((i for i in range(start+1,len(argv)) if argv[i].startswith('-')),len(argv))
    return argv[start:stop] == options


def launch_options(client, argv=None):
    """Grant only reviewed names. Never override an explicit local restriction."""
    probe()
    limited = restrictions(client, settings(client))
    approved = [name for name in APPROVED if name not in limited]
    if client == 'codex':
        options = []
        for name in approved:
            options.extend(['-c', 'mcp_servers.sohub_session.tools.'+name+'.approval_mode="approve"'])
    else:
        allowed = ['mcp__sohub-session__'+name for name in approved]
        options = ['--allowedTools', *allowed] if allowed else []
    report = 'SoHub MCP '+client+' · local bridge lists '+str(len(TOOLS))+' tools'
    if limited:
        report += ' · restricted or conflicting settings for '+', '.join(sorted(limited))
    if argv is not None:
        report += (' · scoped options observed' if launched(client,argv,options)
                   else ' · missing or conflicting supervisor options in running client')
    print(report+' · verify access in the client before unattended work.',file=sys.stderr)
    return options


def render(client, complete=False):
    """Produce an isolated example. Never merge settings or change a client here."""
    check_contract()
    if client == 'codex':
        if complete:
            # A stored transport lets the client preserve future per-tool decisions.
            header = ('[mcp_servers.sohub_session]\ncommand = '+json.dumps(sys.executable)+
                      '\nargs = '+json.dumps(BRIDGE_ARGS)+'\ntool_timeout_sec = 180\n'+
                      'enabled_tools = '+json.dumps(TOOLS)+'\n')
            return header + ''.join('\n[mcp_servers.sohub_session.tools.'+name+']\napproval_mode = "approve"\n'
                                    for name in TOOLS)
        return ('[mcp_servers.sohub_session]\nenabled_tools = '+json.dumps(APPROVED)+
                '\ndefault_tools_approval_mode = "approve"\n')
    if client == 'claude':
        allowed = CLAUDE if complete else ['mcp__sohub-session__'+name for name in APPROVED]
        return json.dumps({'permissions':{'allow': allowed}}, indent=2)+'\n'
    raise ValueError('Unsupported client')


def matches(client, content, complete=False):
    if len(content)>65536:
        return False
    expected = render(client, complete)
    parse = tomllib.loads if client == 'codex' else lambda value: json.loads(value, object_pairs_hook=distinct)
    return parse(content) == parse(expected)


def stored(client, layers):
    """Conservative file evidence only. No inference about unobserved native profiles or processes."""
    limited = restrictions(client, layers)
    allowed = set()
    for layer in layers:
        if client == 'codex':
            server = layer.get('mcp_servers', {}).get('sohub_session', {})
            if server.get('command') != sys.executable or server.get('args') != BRIDGE_ARGS:
                continue
            if names(server.get('enabled_tools', [])) != set(TOOLS):
                continue
            rules = server.get('tools', {})
            granted = {name for name in TOOLS if rules.get(name, {}).get('approval_mode') == 'approve'}
        elif client == 'claude':
            rules = names(layer.get('permissions', {}).get('allow', []))
            if any(rule == 'mcp__sohub-session' or (rule.startswith('mcp__sohub-session__')
                                                   and rule not in CLAUDE) for rule in rules):
                raise ValueError('Unexpected server-wide rule')
            granted = {name for name, key in zip(TOOLS, CLAUDE) if key in rules}
        else:
            raise ValueError('Unsupported client')
        # Do not combine partial permissions across layers with different precedence.
        if len(granted) > len(allowed):
            allowed = granted
    return allowed - limited


def administrator(action, client):
    probe()
    layers = list(settings(client))
    limited = restrictions(client, layers)
    if limited:
        sys.exit('Conflicting or restricted settings for '+', '.join(sorted(limited))+'. No settings changed.')
    if action == 'render-all':
        sys.stdout.write(render(client, True))
    else:
        missing = set(TOOLS) - stored(client, layers)
        if missing:
            sys.exit('Complete local policy not established for '+', '.join(sorted(missing))+'.')
        print('Stored rules match all '+str(len(TOOLS))+' SoHub names. Verify the running client separately.')


if __name__ == '__main__':
    try:
        if len(sys.argv) != 3 or sys.argv[1] not in ('render','check','render-all','check-all','inspect-all'):
            sys.exit('Usage: mcp-policy.py render|check|render-all|check-all|inspect-all codex|claude.')
        if sys.argv[1] in ('render-all','inspect-all'):
            administrator(*sys.argv[1:])
        elif sys.argv[1] == 'render':
            sys.stdout.write(render(sys.argv[2]))
        elif not matches(sys.argv[2], sys.stdin.read(65537), sys.argv[1] == 'check-all'):
            sys.exit('Unexpected or incomplete fragment.')
        else:
            print('Exact SoHub fragment. Client application still requires verification.')
    except (ValueError, SyntaxError, AttributeError, TypeError, RecursionError, OSError, sp.SubprocessError):
        sys.exit('Cannot verify SoHub policy or contract.')
