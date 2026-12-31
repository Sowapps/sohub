# @author Florent HAZARD <f.hazard@sowapps.com>
"""Prove the checkout boundary and condensed acceptance record offline."""
from pathlib import Path
import json
import runpy
import subprocess as sp
import tempfile
import unittest
from unittest.mock import patch

tool = runpy.run_path(str(Path(__file__).resolve().parents[1]/'scripts/dev/work.py'))
summary = tool['summary']
audit = tool['audit']
prepare = tool['prepare']


class Work(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.root = Path(tmp.name).resolve()
        def git(*args):
            return sp.check_output(['git', *args],cwd=self.root,stderr=sp.PIPE,text=True).strip()
        git('init','-q')
        git('config','user.name','Project')
        git('config','user.email','project@example.test')
        git('config','core.hooksPath','scripts/dev/hooks')
        (self.root/'.gitignore').write_text('local/\n')
        git('add','.gitignore')
        git('commit','-qm','Baseline')
        self.git = git
        self.base = git('rev-parse','HEAD')
        self.record = dict(base=self.base,plan='M',approval='GO')
        self.private = self.root/'local/supervisor'
        self.private.mkdir(parents=True)
        (self.private/'active.json').write_text(json.dumps(self.record))
        (self.private/'holder').write_text('private')

    def test_focused_cases_are_separate_and_stop_on_failure(self):
        cases = tool['browser_cases']
        with patch.object(sp,'run') as run:
            for names in ([],['test','test'],['../test'],['launch-live'],['--help']):
                self.assertRaises(ValueError,cases,self.root,names)
            run.assert_not_called()
            run.side_effect = [sp.CompletedProcess([],code) for code in (0,1)]
            self.assertEqual(cases(self.root,['links','messages','force']),1)
            self.assertEqual([call.kwargs['env']['SOHUB_BROWSER_ONLY'] for call in run.call_args_list],
                             ['links','messages'])
            self.assertTrue(all(call.args[0]==['bash','scripts/dev/checks.sh','browser'] for call in run.call_args_list))

    def test_prepare(self):
        prepare(self.root,self.record)
        path=self.root/'local/plan-m/work'
        self.assertTrue(tool['pinned'](path,self.base))
        self.assertFalse((path/'local/supervisor/holder').exists())
        self.assertEqual(tool['METER']['record_for'](path),self.record)
        with self.assertRaises(ValueError):
            prepare(self.root,self.record)

    def test_changed_or_redirected(self):
        (self.root/'note').write_text('keep')
        with self.assertRaises(ValueError):
            prepare(self.root,self.record)
        self.assertEqual((self.root/'note').read_text(),'keep')
        self.git('add','note')
        self.git('commit','-qm','New baseline')
        (self.root/'local/plan-m').symlink_to(self.private)
        with self.assertRaises(ValueError):
            prepare(self.root,dict(self.record,base=self.git('rev-parse','HEAD')))
        self.assertFalse((self.private/'work').exists())

    def test_audit(self):
        source = self.root/'sample.py'
        source.write_text('pass\n')
        with self.assertRaises(ValueError):
            audit(self.root,self.base)
        source.write_bytes(b'# '+tool['HEADER']+b'\n')
        self.assertIn('1 paths',audit(self.root,self.base))
        (self.root/'file').symlink_to(self.private/'holder')
        with self.assertRaises(ValueError):
            audit(self.root,self.base)


class Matrix(unittest.TestCase):
    runlog = ('2 suites · changes since baseline · archive-web1 terminal\n'
              '11:40:00 End terminal 88s exit 0\n11:40:01 End archive-web1 89s exit 0\n'
              'Finished in 89 s · failed none · passed only alone none\n')

    def test_complete(self):
        self.assertEqual(summary(self.runlog,0)['checks'],{'terminal':88,'archive-web1':89})
        self.assertIsNone(summary(self.runlog,1))

    def test_incomplete_or_foreign(self):
        self.assertIsNone(summary('',0))
        self.assertIsNone(summary(self.runlog.replace('End terminal','End codex'),0))
        self.assertIsNone(summary(self.runlog.split('Finished')[0],0))

    def test_release_input_diagnostics(self):
        def finish(line):
            return summary(self.runlog.replace('Finished',line+'\nFinished'),0)
        for line in ('Proofs 3 · inputs stable · inventory 1 ms','Proofs 1 · inputs changed · inventory 1 ms',
                     'Proofs 1 · inputs unavailable · inventory 1 ms','Proofs 0 · inputs unknown · inventory 0 ms'):
            self.assertIsNone(finish(line))
        value = finish('Proofs 2 · inputs stable · inventory 342 ms')
        self.assertEqual(value['inventory_ms'],342)
        self.assertEqual((value['attempts'],value['suite_seconds'],value['retained_seconds']),(2,177,0))

    def test_invalid_extra_record(self):
        for line in ('without a record for this revision','95s exit 0'):
            self.assertIsNone(summary(self.runlog.replace('Finished','11:42:00 End terminal '+line+'\nFinished'),0))

    def test_failure_and_retry(self):
        failed=self.runlog.replace('88s exit 0','88s exit 2').replace('failed none','failed terminal')
        self.assertEqual(summary(failed,1)['failed'],['terminal'])
        retry=failed.replace('Finished','11:42:00 End terminal 90s exit 0\nFinished').replace(
            'failed terminal · passed only alone none','failed none · passed only alone terminal')
        self.assertEqual(summary(retry,0)['retried'],['terminal'])
        self.assertEqual(summary(retry,0)['suite_seconds'],267)


if __name__ == '__main__':
    unittest.main()
