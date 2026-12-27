#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Render or audit the scoped SoHub client policy. Never edit client settings."""
import ast
import json
from pathlib import Path
import sys
import tomllib

TOOLS = sorted(('sohub_status', 'sohub_route', 'sohub_start', 'sohub_post', 'sohub_plan',
                'sohub_question', 'sohub_resolve', 'sohub_peers', 'sohub_peer_send'))
CLAUDE = ['mcp__sohub-session__'+name for name in TOOLS]


def check_contract():
    module = ast.parse(Path(__file__).with_name('sohub-mcp.py').read_text())
    table, = [node.value for node in module.body if isinstance(node, ast.Assign)
              and getattr(node.targets[0], 'id', None) == 'TOOLS']
    if sorted(key.value for key in table.keys) != TOOLS:
        raise ValueError('Review the changed tool list before distribution')


def render(client):
    check_contract()
    if client == 'codex':
        return ('[mcp_servers.sohub_session]\nenabled_tools = '+json.dumps(TOOLS)+
                '\ndefault_tools_approval_mode = "approve"\n')
    if client == 'claude':
        return json.dumps({'permissions':{'allow': CLAUDE}}, indent=2)+'\n'
    raise ValueError('Unsupported client')


def matches(client, content):
    expected = render(client)
    parse = tomllib.loads if client == 'codex' else json.loads
    return parse(content) == parse(expected)


if __name__ == '__main__':
    try:
        if len(sys.argv) != 3 or sys.argv[1] not in ('render','check'):
            sys.exit('Usage: mcp-policy.py render|check codex|claude. Check reads an isolated fragment from stdin.')
        if sys.argv[1] == 'render':
            sys.stdout.write(render(sys.argv[2]))
        elif not matches(sys.argv[2], sys.stdin.read(65537)):
            sys.exit('Unexpected or incomplete fragment.')
        else:
            print('Exact SoHub fragment. Client application still requires verification.')
    except (ValueError, SyntaxError, AttributeError, TypeError):
        sys.exit('Cannot verify SoHub policy or contract.')
