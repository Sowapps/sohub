#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Exercise the audit through its CLI using a disposable repository."""
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
import unittest

SCRIPT = Path('scripts/dev/specs.py')
PAGE = Path('docs/spec/target/device.md')
CURRENT = Path('docs/spec/current/device.md')
HISTORY = Path('docs/spec/history.md')
REQUEST = """## DV-001 Resume transfer

- Status: retained
- Horizon: unassigned
- Source: [Decision](../../decision.md#transfer)
- Evidence: [Observed](../current/device.md#observed)

Resume queued and active transfers.
"""


class AuditTest(unittest.TestCase):
    def write(self, name, content):
        path = self.root/name
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text(content)

    def git(self, *args):
        return subprocess.check_output(['git', '-c', 'user.name=Test', '-c', 'user.email=test@example.org',
                                        *args], cwd=self.root, text=True).strip()

    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name)
        self.git('init', '-q')
        self.write(SCRIPT, (Path(__file__).resolve().parents[1]/SCRIPT).read_text())
        self.write('docs/README.md', '[Spec](spec/README.md) [Roles](guides/README.md)')
        self.write('docs/guides/README.md', '[Review](review.md)')
        self.write('docs/guides/review.md', '# Review')
        self.write('docs/spec/README.md', '[Now](current/README.md) [Next](target/README.md) [Past](history.md)')
        self.write('docs/spec/current/README.md', '[Device](device.md)')
        self.write('docs/spec/target/README.md', '[Device](device.md)')
        self.write('docs/decision.md', '# Transfer')
        self.write(CURRENT, '## Observed\n')
        self.write(PAGE, REQUEST)
        self.write(HISTORY, '# Past')
        self.git('add', '.')
        self.git('commit', '-qm', 'Baseline')
        self.base = self.git('rev-parse', 'HEAD')

    def check(self, failure=None, base=None):
        result = subprocess.run([sys.executable, '-IB', str(SCRIPT), '--base', base or self.base],
                                cwd=self.root, text=True, capture_output=True)
        if failure is None:
            self.assertEqual(result.returncode, 0, result.stderr)
        else:
            self.assertNotEqual(result.returncode, 0)
            self.assertIn(failure, result.stderr)
        return result.stdout

    def close_request(self):
        (self.root/PAGE).unlink()
        self.write('docs/spec/target/README.md', 'No open needs.')

    def test_partial_then_complete(self):
        self.check()
        self.write(CURRENT, '## Observed\nQueued transfers resume.')
        self.write(PAGE, REQUEST.replace('queued and active', 'active'))
        self.check()
        self.write(CURRENT, '## Observed\n- Delivered: DV-001\nAll transfers resume.')
        self.check('duplicate DV-001')
        self.close_request()
        self.assertIn('retained -> Delivered', self.check())

    def test_split_and_disposition(self):
        self.write(PAGE, REQUEST.replace('001', '002') + REQUEST.replace('001', '003'))
        self.write(HISTORY, '- Superseded: DV-001 -> DV-002, DV-003')
        self.check()
        self.write(HISTORY, '- Superseded: DV-001 -> DV-002, DV-002')
        self.check('duplicate replacement')
        self.write(HISTORY, '- Superseded: DV-001 -> DV-004')
        self.check('missing replacement')
        self.write(HISTORY, '- Superseded: DV-001 -> DV-004\n- Superseded: DV-004 -> DV-001')
        self.check('cyclic')
        self.close_request()
        self.write(HISTORY, '- Withdrawn: DV-001')
        self.check()
        self.git('commit', '-qam', 'Withdrawal')
        self.write(HISTORY, '- Superseded: DV-001 -> DV-002')
        self.check('rewritten disposition', 'HEAD')

    def test_partial_split_preserves_unassigned_suggestion(self):
        idea = REQUEST.replace('001','004').replace('retained','proposed')
        self.write(PAGE, REQUEST + idea)
        self.git('commit', '-qam', 'Record an independent suggestion')
        before = self.git('rev-parse','HEAD')
        self.write(HISTORY, '- Superseded: DV-001 -> DV-002, DV-003')
        self.write(CURRENT, '## Observed\n- Delivered: DV-002\nQueued transfers resume.')
        remaining = REQUEST.replace('001','003').replace('queued and active','active').replace('unassigned','short-term')
        self.write(PAGE, remaining + idea)
        self.check(base=before)
        self.write(PAGE, idea)
        self.check('missing replacement', before)
        self.write(PAGE, remaining + idea.replace('proposed','approved'))
        self.check('proposal needs decision evidence', before)
        self.write(HISTORY, '- Superseded: DV-001 -> DV-002, DV-003\n- Decision: DV-004 [Decision](../decision.md#transfer)')
        self.check(base=before)
        self.write(HISTORY, '- Superseded: DV-001 -> DV-002, DV-003\n- Superseded: DV-004 -> DV-005')
        self.write(PAGE, remaining + idea.replace('proposed','approved').replace('004','005'))
        self.check('proposal needs decision evidence', before)

    def test_lost_after_commit(self):
        self.close_request()
        self.git('commit', '-qam', 'Lost')
        self.check('lost entry DV-001')
        self.check('Specification audit failed', 'nonexistent')

    def test_ambiguous_request(self):
        for old, new, error in (
                ('DV-001', 'UNKNOWN', 'invalid target heading'),
                ('retained', 'done', 'unknown status'),
                ('retained', 'retained\n- Status: proposed', 'exactly one Status'),
                ('- Horizon:', '-', 'exactly one Horizon'),
                ('unassigned', 'maybe', 'unknown horizon'),
                ('- Evidence:', '-', 'exactly one Evidence'),
                ('[Decision](../../decision.md#transfer)', 'unknown', 'local Source'),
                ('#transfer', '#missing', 'missing fragment'),
                ('../../decision.md', '../../../local/private.md', 'missing link destination')):
            with self.subTest(new=new):
                self.write(PAGE, REQUEST.replace(old, new))
                self.check(error)

    def test_unlisted_and_missing(self):
        self.write('docs/guides/new.md', 'Unlisted')
        self.check('unlisted page')
        self.write('docs/guides/README.md', '[New](new.md) [Review](review.md)')
        self.check()
        shutil.rmtree(self.root/'docs/spec/current')
        self.check('missing current specification')

    def test_prompt_covers_new_staged_and_committed(self):
        self.write('src/feature.php', 'New')
        self.assertIn('Review specification impact', self.check())
        self.git('add', 'src')
        self.assertIn('src/feature.php', self.check())
        self.git('commit', '-qm', 'Feature')
        self.assertIn('src/feature.php', self.check())


if __name__ == '__main__':
    unittest.main()
