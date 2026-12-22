# @author Florent HAZARD <f.hazard@sowapps.com>
"""Exercise the development tools with a disposable baseline and session."""
import json
import os
import shutil
import subprocess
import tempfile
import uuid
from pathlib import Path

source = Path(__file__).resolve().parents[1]
with tempfile.TemporaryDirectory() as work:
    root = Path(work)
    dev = root / 'scripts/dev'
    dev.mkdir(parents=True)
    for name in ['plan.php', 'usage.py']:
        shutil.copy(source / 'scripts/dev' / name, dev)
    register = root / 'docs/governance/v1.md'
    register.parent.mkdir(parents=True)
    ids = list('abcdefghijkl')
    register.write_text('- [x] `old` existing\n' + ''.join(f'- [ ] `{i}` sample\n' for i in ids))
    def lot(items):
        return json.dumps([dict(name='trial', minutes=[120, 180], outcomes=items)])
    (root / 'old').write_text(lot(ids[:3]))
    for items, status in [(ids, 0), (['old'], 2), (['missing'], 2), (['a', 'a'], 2)]:
        (root / 'new').write_text(lot(items))
        result = subprocess.run(['php', dev / 'plan.php', 'new', 'old'], cwd=root, capture_output=True, text=True)
        assert result.returncode == status
        if status == 0:
            assert 'added 9' in result.stdout and 'Review:' in result.stdout
    binding = root / 'local/supervisor/thread'
    binding.parent.mkdir(parents=True)
    key = str(uuid.uuid4())
    binding.write_text(key)
    (root / 'sessions').mkdir()
    with (root / 'sessions' / f'rollout-{key}.jsonl').open('w') as f:
        def event(kind, **kwargs):
            print(json.dumps(dict(timestamp='2026-12-22T10:00:00Z', type='event_msg',
                                  payload=dict(type=kind, **kwargs))), file=f)
        event('token_count', info={'total_token_usage': {'total_tokens': 100}})
        event('task_started', turn_id='a')
        event('token_count', info={'total_token_usage': {'total_tokens': 130}})
        event('task_complete', turn_id='a', last_agent_message='PRIVATE')
        event('task_started', turn_id='b')
    output = subprocess.check_output(['python3', '-IB', dev / 'usage.py', '--previous'],
                                    env=dict(os.environ, CODEX_HOME=work, CODEX_THREAD_ID=key), text=True)
    assert 'total_tokens 30' in output and 'PRIVATE' not in output and 'quota unknown' in output
    print('Planning tools passed.')
