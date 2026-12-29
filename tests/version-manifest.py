# @author Florent HAZARD <f.hazard@sowapps.com>
"""Offline version history. Inputs stand in for Git trees, independent of the checkout depth."""
from pathlib import Path
import json
import re
import runpy


check = runpy.run_path(str(Path(__file__).resolve().parents[1] / 'scripts/dev/version-manifest.py'))
file = check['VERSION_FILE']
r4 = check['R4']


def product(version, suffix=b''):
    return b'100644', b"    private const string VERSION = 'v1.2.0-r%d';\n" % version + suffix


def inspect(commits):
    return check['manifest'](commits, lambda digest: digest, history=True)


def changed(snapshot):
    return {name for name, data in snapshot['components'].items() if data['changedSincePrevious']}


entry = b'100644', b'blob'
base = [(r4, {file: product(4), b'android/app/build.gradle': entry, b'web/a.js': entry,
              b'scripts/remote/link.php': entry, b'src/Link/Shared.php': entry})]
initial = inspect(base)
assert initial['previousVersion'] is None
assert initial['androidBaseline']['code'] == 414
assert all(data['changedSincePrevious'] is None for data in initial['components'].values())
version_only = base + [('label', {file: product(5), b'docs/change.md': entry, b'scripts/dev/check.py': entry})]
same = inspect(version_only)
assert same['version'] == 'v1.2.0-r5' and same['previousVersion'] == 'v1.2.0-r4'
assert changed(same) == set() and same['androidBaseline']['changed'] is False
assert same['components']['server']['lastChange']['revision'] == r4
assert same['history'][0]['revision'] == r4
assert changed(inspect(version_only + [('fix', {file: product(5, b'new behavior')})])) == {'server', 'web'}
assert changed(inspect(version_only + [('fix', {b'web/a.js': None})])) == {'web'}
assert changed(inspect(version_only + [('fix', {b'src/Link/Shared.php': None})])) == {'server', 'connector'}
assert changed(inspect(version_only + [('fix', {b'scripts/remote/link.php': (b'100755', b'blob')})])) == {'connector'}
assert changed(inspect(version_only + [('fix', {b'database/001.sql': entry})])) == {'server'}
for path in (b'scripts/dev/driver.py', b'scripts/dev/forge-link.py'):
    assert changed(inspect(version_only + [('fix', {path: entry})])) == {'connector'}
updated = inspect(version_only + [('fix', {b'android/Launcher.java': entry})])
assert changed(updated) == {'android'} and updated['androidBaseline']['changed'] is True
assert updated['components']['android']['lastChange'] == {'revision': 'fix', 'version': 'v1.2.0-r5'}
reverted = inspect(version_only + [('fix', {b'android/Launcher.java': entry}), ('undo', {b'android/Launcher.java': None})])
assert changed(reverted) == set() and reverted['components']['android']['lastChange']['revision'] == 'undo'
for value in (None, product(5, product(6)[1]), entry):
    try:
        inspect(base + [('invalid', {file: value})])
    except ValueError:
        continue
    raise AssertionError('Missing or ambiguous product version accepted')
# A workstation may cache the plugin by manifest version. Exercise the actual archive as well.
root = Path(__file__).resolve().parents[1]
plugin = json.loads((root/'scripts/remote/.claude-plugin/plugin.json').read_text())
release, = re.findall(r"private const string VERSION = 'v([^']+)';", (root/'src/Http/Web.php').read_text())
assert plugin['version'] == release, 'The installed channel must identify the same release as the server'
channel = (root/'scripts/remote/claude-channel.py').read_text()
announced, = re.findall(r"'serverInfo':\s*\{'name': 'sohub', 'version': '([^']+)'\}", channel)
assert announced == release, 'The running channel must identify the same release as the server'
print('Version manifest checks passed')
