# @author Florent HAZARD <f.hazard@sowapps.com>
"""Contract decisions, independent of the delivery environment."""
from pathlib import Path
import re
import runpy
import subprocess
import tempfile
from unittest.mock import patch

impact = runpy.run_path(str(Path(__file__).resolve().parents[1]/'scripts/dev/impact.py'))
trace = impact['trace']
assert set(trace(['message-storage'])) == {'restore','message-receipts','message-phone','foxie-api','foxie-services'}
assert set(trace(['message-recovery'])) == {'message-phone'}
assert set(trace(['assistant-rights'])) == {'foxie-api','foxie-services'}
assert set(trace(['assistant-storage'])) == {'foxie-api','foxie-services','restore'}
assert set(trace(['assistant-transport'])) == {'foxie-services'}
assert set(trace(['browser-fixtures'])) == {
    'account-page','work-client','spoken-input','session-phone','feature-api','message-phone'}
for entry in ('browser-open.cjs','browser-policy.json','launch-live.cjs'):
    assert re.fullmatch(impact['ALLOWED']['browser-fixtures'], 'tests/access/'+entry)
assert set(trace(['supervision'])) == {'supervisor-unit','supervisor-integration'}
assert set(trace(['draft'])) == {'terminal-draft'}
assert {'account-page','foxie-api','foxie-services'} <= set(trace(['account-page']))
assert {'spoken-input','version-check','session-phone','message-phone'} <= set(trace(['spoken-input']))
assert {'work-client','session-mcp','message-receipts'} <= set(trace(['work-client']))
assert {'feature-api','session-ports','foxie-api'} <= set(trace(['feature-index']))
assert not re.fullmatch(impact['ALLOWED']['spoken-input'], 'src/Http/AccountSite.php')
assert set(trace(['release-version'])) == {'version-check'}
assert set(trace(impact['ALLOWED'])) == impact['CATEGORIES'].keys() - {'manifest'}
asset = "'dictation.js' => 'text/javascript',"
with_voice = "'voice-field.js' => 'text/javascript', "+asset
assert impact['speech_asset_only'](['-'+asset,'+'+with_voice])
assert not impact['speech_asset_only'](['-'+asset,'+'+with_voice+'extra'])
validate = impact['validate']
for name, expected in {
    'database/087_session_context.sql': {'restore','session-api','session-phone'},
    'src/Link/TmuxPermission.php': {'session-ports','session-api','terminal-draft'},
    'scripts/dev/mcp-install.py': {'session-mcp'},
    'tests/workstation-exchange.py': {'session-mcp'},
    'tests/access/trees.cjs': {'spoken-input'},
    'tests/dictation-edits.cjs': {'spoken-input'},
    'src/Infrastructure/TerminalCancel.php': {'session-api','session-phone','foxie-api'},
    'src/Application/Actions.php': {'session-phone','message-receipts','session-mcp'},
    'web/shell.php': {'session-phone','message-phone','foxie-api'},
    'src/Http/Mcp/Tools.php': {'session-mcp','foxie-api','foxie-services'},
}.items():
    preferred = next(key for key, pattern in impact['ALLOWED'].items() if re.fullmatch(pattern, name))
    groups = validate([name], {name:dict(contract=preferred, reason='Session changes')})
    assert expected <= groups.keys(), name
assert not re.fullmatch(impact['ALLOWED']['session-link'], 'src/Link/OtherAdapter.php')
assert not re.fullmatch(impact['ALLOWED']['session-screen'], 'web/app.js')
for name, contract in [('tests/access/message-recovery.cjs','message-recovery'),
                       ('src/Infrastructure/Queue/HeldMessages.php','message-lifetime'),
                       ('database/084_message_lifetime.sql','message-storage'),('scripts/dev/assistant_guide.service','assistant-transport'),
                       ('web/account.css','assistant-consent'),
                       ('docs/design/assistant-wake.php','assistant-consent'),
                       ('docs/design/assistant-link.html','assistant-transport'),
                       ('tests/assistant-journey/fixture.php','assistant-chat')]:
    assert validate([name],{name:dict(contract=contract,reason='Private assistant')}) == trace([contract])
try:
    validate(['src/Infrastructure/HostLink.php'],{'src/Infrastructure/HostLink.php':dict(contract='message-recovery',reason='Wrong domain')})
except ValueError:
    pass
else:
    raise AssertionError('A mobile view alone cannot cover the host')
path = 'src/Infrastructure/AgentDialogues.php'
good = dict(contract='assistant-chat',reason='assistant consent branch')
assert validate({path},{path:good}) == trace(['assistant-chat'])
for entries in ({},{path:dict(good,reason='')},{path:dict(good,contract='draft')},{path:good,'extra':good}):
    try:
        validate({path},entries)
    except ValueError:
        pass
    else:
        raise AssertionError('Expected refusal')
version = impact['version_only']
for name, addition in [
    ('docker/compose.forge.yaml', '+    SOHUB_EVENT_CALLBACK_DOMAINS: ${SOHUB_EVENT_CALLBACK_DOMAINS:-}'),
    ('web/account.css', '+.rows .wake { flex: 1 1 100%; display: grid; gap: 8px; justify-items: start; }'),
]:
    diff = 'diff\nindex\n--- file\n+++ file\n' + addition
    with patch('subprocess.check_output', return_value=diff):
        assert impact['guarded_patch']('.', 'base', 'head', name)
    with patch('subprocess.check_output', return_value=diff+'\n+unrelated change'):
        assert not impact['guarded_patch']('.', 'base', 'head', name)
assert version('src/Http/Web.php', ["-private const string VERSION = 'v1.0.0';",
                                   "+private const string VERSION = 'v1.1.0-r1';"])
assert not version('src/Http/Web.php', ['-host=10.1.2.3','+host=10.1.2.4'])
assert impact['deployable']({'foxie-api','version-check'})
assert not impact['deployable']({'version-check','supervisor-unit'})
# A real repository: the reviewed digest must ignore local object abbreviation.
with tempfile.TemporaryDirectory() as root:
    def git(*args):
        return subprocess.check_output(
            ['git','-c','user.name=Test','-c','user.email=test@example.invalid',
             '-c','commit.gpgsign=false','-c','core.hooksPath=/dev/null',*args],
            cwd=root, text=True).strip()
    git('init','-q')
    revisions = []
    for content in ('before\n','after\n'):
        Path(root,'note.txt').write_text(content)
        git('add','note.txt')
        git('commit','-q','-m','Fixture')
        revisions.append(git('rev-parse','HEAD'))
    digests = set()
    for length in ('4','20','40'):
        git('config','core.abbrev',length)
        digests.add(impact['patch_id'](root,*revisions,['note.txt']))
    assert len(digests) == 1
print('Impact coverage passed.')
