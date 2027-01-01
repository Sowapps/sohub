# @author Florent HAZARD <f.hazard@sowapps.com>
"""Contract decisions, independent of the delivery environment."""
from pathlib import Path
import runpy

impact = runpy.run_path(str(Path(__file__).resolve().parents[1]/'scripts/dev/impact.py'))
trace = impact['trace']
assert set(trace(['assistant-rights'])) == {'foxie-api','foxie-services'}
assert set(trace(['assistant-storage'])) == {'foxie-api','foxie-services','restore'}
assert set(trace(['assistant-transport'])) == {'foxie-services'}
assert set(trace(['supervision'])) == {'supervisor-unit','supervisor-integration'}
assert set(trace(['draft'])) == {'terminal-draft'}
assert set(trace(['release-version'])) == {'version-check'}
assert set(trace(impact['ALLOWED'])) == impact['CATEGORIES'].keys() - {'manifest'}
validate = impact['validate']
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
assert version('src/Http/Web.php', ["-private const string VERSION = 'v1.0.0';",
                                   "+private const string VERSION = 'v1.1.0-r1';"])
assert not version('src/Http/Web.php', ['-host=10.1.2.3','+host=10.1.2.4'])
assert impact['deployable']({'foxie-api','version-check'})
assert not impact['deployable']({'version-check','supervisor-unit'})
print('Impact coverage passed.')
