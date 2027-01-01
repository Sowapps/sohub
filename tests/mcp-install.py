# @author Florent HAZARD <f.hazard@sowapps.com>
"""Exercise real file operations exclusively on private temporary profiles."""
from contextlib import redirect_stdout
import io
import json
import os
from pathlib import Path
import runpy
import tempfile
import tomllib
from unittest.mock import patch

installer = runpy.run_path(str(Path(__file__).resolve().parents[1]/'scripts/dev/mcp-install.py'))
policy = installer['policy']


def change(action, token=None):
    output = io.StringIO()
    with redirect_stdout(output):
        installer['apply'](client,action,token)
    assert 'private-value' not in output.getvalue()
    return output.getvalue().strip().split()[-1]


def refused(action, token=None):
    old = path.read_bytes() if path.exists() else None
    try:
        change(action,token)
    except ValueError:
        assert old==(path.read_bytes() if path.exists() else None)
        return
    raise AssertionError('Expected refusal')


with tempfile.TemporaryDirectory() as home, patch.dict(os.environ, HOME=home,CODEX_HOME=home,CLAUDE_CONFIG_DIR=home):
    policy['probe']()
    with patch.dict(policy,probe=policy['check_contract']):
        for client,initial,conflict in [
                ('codex',b'# private-value\n[mcp_servers.other]\ncommand="elsewhere"\n',
                 b'[mcp_servers.sohub_session]\ndisabled_tools=["sohub_plan"]'),
                ('claude',b'{"permissions":{"allow":["mcp__other__read"],"deny":["Bash"]},"key":"private-value"}',
                 b'{"permissions":{"ask":["mcp__sohub-session__*"]}}')]:
            path = installer['profile'](client)
            assert path.parent==Path(home)
            backup = path.with_name('.'+path.name+'.sohub-backup')
            for original in (None,initial):
                if original:
                    path.write_bytes(original)
                token = change('install')
                assert not backup.exists()
                refused('install','stale')
                change('install',token)
                assert backup.stat().st_mode & 0o777==0o600
                installed = path.read_bytes()
                assert policy['stored'](client,list(policy['settings'](client)))==set(policy['TOOLS'])
                if original:
                    if client=='codex':
                        assert installed.startswith(original)
                    else:
                        permissions = json.loads(installed)['permissions']
                        assert permissions==dict(deny=['Bash'],allow=['mcp__other__read',*policy['CLAUDE']])
                inode = path.stat().st_ino
                change('install',token)
                assert path.stat().st_ino==inode
                restore = change('restore')
                path.write_bytes(installed+b' ')
                refused('restore',restore)
                path.write_bytes(installed)
                change('restore',restore)
                assert not backup.exists() and (path.read_bytes() if path.exists() else None)==original
            path.write_bytes(conflict)
            refused('install')
            path.write_bytes(b'broken private-value')
            refused('install')
            path.unlink()
            path.symlink_to(Path(home)/'absent')
            refused('install')
            path.unlink()
            print(client,'preview, exact names, repeat, refusal, conflict and rollback passed')
