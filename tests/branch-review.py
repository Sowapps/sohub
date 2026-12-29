#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
import json
from pathlib import Path
import subprocess as sp
import sys
import tempfile

tool = Path(__file__).resolve().parents[1] / 'scripts/dev/branch-review.py'
with tempfile.TemporaryDirectory() as directory:
    root = Path(directory)
    repo = root / 'repo'
    repo.mkdir()

    def git(*args):
        return sp.check_output(['git', '-c', 'user.name=Test', '-c', 'user.email=test@example.org',
                                '-c', 'commit.gpgsign=false', '-c', 'core.hooksPath=/dev/null', *args],
                               cwd=repo, text=True).strip()

    git('init', '-q')
    (repo/'old').write_text('content')
    git('add', 'old')
    git('commit', '-qm', 'Initial')
    base = git('rev-parse', 'HEAD')
    git('mv', 'old', 'new')
    git('commit', '-qm', 'Change')
    data = dict(base=base, head=git('rev-parse', 'HEAD'), verdict='ACCEPT',
                criteria={'journey': 'case 1'}, files={'old': 'removal', 'new': 'replacement'})
    scope, report = root/'scope', root/'report'
    scope.write_text(json.dumps({'criteria': [{'journey': 'test'}]}))

    def test(expected, lot=1, **change):
        report.write_text(json.dumps({**data, **change}))
        result = sp.run([sys.executable, '-IB', tool, base, scope, str(lot), report],
                        cwd=repo, capture_output=True)
        if result.returncode != expected:
            raise AssertionError(result)

    test(0)
    test(1, lot=0)
    test(1, criteria={})
    test(1, files={'new': 'replacement'})
    test(1, files={'old': ' ', 'new': 'replacement'})
    test(1, head=base)
    test(1, verdict='REVISE')
    unusual = ['a\rb', 'a\nb']
    for path in unusual:
        (repo/path).write_text('distinct paths')
    git('add', '--', *unusual)
    git('commit', '-qm', 'Separate names')
    data['head'] = git('rev-parse', 'HEAD')
    data['files']['a\nb'] = 'line feed'
    test(1)
    data['files']['a\rb'] = 'carriage return'
    test(0)
    (repo/'new').write_text('changed')
    test(1)
print('Branch review coverage and refusals passed')
