# @author Florent HAZARD <f.hazard@sowapps.com>
import runpy
from pathlib import Path

policy = runpy.run_path(str(Path(__file__).resolve().parents[1]/'scripts/dev/mcp-policy.py'))
for client in ('claude','codex'):
    content = policy['render'](client)
    check = policy['matches']
    assert check(client, content)
    assert not check(client, content.replace('sohub_plan','*'))
    assert not check(client, content.replace('sohub_route','sohub_status'))
    assert not check(client, content.replace('sohub_session','other').replace('sohub-session','other'))
print('Exact SoHub tool list verified on both clients. Wildcard, other server and duplicates refused.')
