# @author Florent HAZARD <f.hazard@sowapps.com>
"""Prove the checkout boundary and condensed acceptance record offline."""
from pathlib import Path
import hashlib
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
matrix = runpy.run_path(str(tool['DEV']/'matrix.py'))
release = matrix['EVIDENCE']['release_checks']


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

    def commit(self):
        self.git('add','-A')
        self.git('commit','-qm','Fixture')
        return self.git('rev-parse','HEAD')

    def test_documentation_delivery(self):
        path = self.root/'README.md'
        path.write_text('Instructions\n')
        head = self.commit()
        with patch.object(sp,'run',wraps=sp.run) as called:
            for mode in ('work','release'):
                self.assertEqual(tool['run'](self.root,self.record,mode),0)
            self.assertTrue(all(call.args[0][0]=='git' for call in called.call_args_list))
        self.assertFalse((self.root/'local/checks').exists())
        review = dict(impact='Instructions only', checks={})
        record = dict(self.record,review=review)
        def verify(action='publish'):
            release(self.root,self.private,record,head,action)
        for action in ('publish','close','suspend'):
            verify(action)
        self.assertRaises(ValueError,verify,'deploy')
        for changed in (dict(checks={'test':1}),dict(impact=' '),dict(matrix='old')):
            with patch.dict(review,changed):
                self.assertRaises(ValueError,verify)
        (self.root/'hidden').write_text('untracked')
        self.assertRaises(ValueError,verify)
        self.assertRaises(ValueError,tool['run'],self.root,self.record,'release')
        self.commit()
        self.assertRaises(ValueError,verify)

    def test_modes_and_moves(self):
        path = self.root/'README.md'
        path.write_text('Instructions\n')
        plain = self.commit()
        path.chmod(0o755)
        executable = self.commit()
        path.chmod(0o644)
        regular = self.commit()
        path.rename(self.root/'code.py')
        code = self.commit()
        (self.root/'code.py').rename(path)
        renamed = self.commit()
        (self.root/'docs').mkdir()
        (self.root/'docs/link.md').symlink_to('../README.md')
        linked = self.commit()
        path.write_bytes(b'Not plain text\0')
        binary = self.commit()
        for old, new in ((plain,executable), (executable,regular), (code,renamed), (renamed,linked), (linked,binary)):
            self.assertEqual(matrix['required'](matrix['diff'](self.root,old,new)),matrix['FULL'])
        self.assertRaises(sp.CalledProcessError,matrix['diff'],self.root,code,plain)

    def test_mixed_delivery_and_stale_receipt(self):
        path = self.root/'tests'
        path.mkdir()
        (path/'test_work.py').write_bytes(b'# '+tool['HEADER']+b'\n')
        self.commit()
        (self.root/'README.md').write_text('Instructions\n')
        head = self.commit()
        self.git('update-ref','refs/remotes/origin/main',head)
        checks = self.root/'local/checks'
        checks.mkdir()
        review = dict(impact='Changed release runner',checks={})
        record = dict(self.record,review=review,baseline='b'*64)
        def verify(action='publish'):
            release(self.root,self.private,record,head,action)
        self.assertRaises(KeyError,verify)
        suite = 'tooling'
        review.update(matrix='checks/release.json',checks={suite:2})
        (checks/f'{head[:10]}-{suite}-case.log').write_text(f'Start {head} {suite}\nEnd {suite} 2s exit 0\n')
        def receipt(**changes):
            data = dict(revision=head, base=self.base, baseline=record['baseline'], mode='release',
                        checks=review['checks'],failed=[])
            raw = json.dumps(dict(data,**changes)).encode()
            (checks/'release.json').write_bytes(raw)
            review.update(matrix_digest=hashlib.sha256(raw).hexdigest())
        receipt()
        verify()
        self.assertRaises(ValueError,verify,'deploy')
        for case in (dict(revision=self.base),dict(base=head),dict(baseline='a'*64),
                     dict(mode='work'),dict(mode='stable'),dict(failed=[suite])):
            receipt(**case)
            self.assertRaises(ValueError,verify)
        (self.root/'.config').write_text('setting')
        head = self.commit()
        (checks/f'{head[:10]}-{suite}-case.log').write_text(f'Start {head} {suite}\nEnd {suite} 2s exit 0\n')
        receipt()
        self.assertRaises(ValueError,verify)


    def test_phone_reuse(self):
        checks = self.root/'local/checks'
        checks.mkdir(exist_ok=True)
        head = self.base
        context = 'a'*64
        gate = matrix['EVIDENCE']
        path = self.root/'tests/access'
        path.mkdir(parents=True,exist_ok=True)
        (path/'phone.cjs').write_text('case changed')
        changed = self.commit()
        for suite in ('terminal','browser-phone'):
            log = checks/f'{head[:10]}-{suite}-original.log'
            log.write_text(f'Start {head} {suite}\nEnd {suite} 1s exit 0\n')
            log.chmod(0o600)
            proof = log.with_suffix('.proof')
            proof.write_text(gate['suite_stamp'](log,head,suite,context)[1])
            proof.chmod(0o600)
        reuse = gate['reusable']
        self.assertEqual(reuse(checks,{checks},changed,'terminal',context)[0],1)
        self.assertRaises(ValueError,reuse,checks,{checks},changed,'browser-phone',context)
        self.assertRaises(ValueError,reuse,checks,{checks},changed,'terminal','b'*64)
        (checks/f'{changed[:10]}-terminal-interrupted.attempt').touch()
        self.assertRaises(ValueError,reuse,checks,{checks},changed,'terminal',context)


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
