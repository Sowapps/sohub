# @author Florent HAZARD <f.hazard@sowapps.com>
"""Offline exercises of the assignment listing and Codex preparation. No client, account or network."""
from contextlib import redirect_stderr, redirect_stdout
import io
import json
from pathlib import Path
import runpy
import subprocess as sp
import tempfile
import unittest
from unittest.mock import patch

TOOL = runpy.run_path(str(Path(__file__).resolve().parents[1]/'scripts/dev/assignments.py'))
listing, prepare = TOOL['listing'], TOOL['prepare']


def allow():
    pass


def refuse():
    raise sp.CalledProcessError(1,'authority')


class Assignments(unittest.TestCase):
    def setUp(self):
        temporary = tempfile.TemporaryDirectory()
        self.addCleanup(temporary.cleanup)
        self.base = Path(temporary.name)
        self.root = self.base/'project'
        self.jobs = self.root/'local/assignments'
        self.jobs.mkdir(parents=True)

    def job(self, name, status=None):
        job = self.jobs/name
        job.mkdir()
        if status is not None:
            (job/'status.json').write_text(status if isinstance(status,str) else json.dumps(status))
        return job

    def repository(self):
        def git(*args):
            sp.run(['git','-c','user.name=Test','-c','user.email=test@example.invalid',*args],
                   cwd=self.root,env=TOOL['ENV'],check=True,capture_output=True)
        git('init','-q')
        (self.root/'tracked').write_text('committed\n')
        git('add','tracked')
        git('commit','-qm','Start')

    def test_listing_reports_numbers_without_content(self):
        job = self.job('done',dict(state='review',seconds=12.5,denied=0,note='PRIVATE'))
        (job/'work/vendor/package').mkdir(parents=True)
        (job/'work/vendor/package/file').write_bytes(b'12345')
        self.job('refused',dict(state='interrupted',client='codex',denied=2))
        result = listing(self.root)
        self.assertEqual(result['version'],1)
        done, refused = result['assignments']
        self.assertEqual(done,dict(name='done',client='claude',state='review',unfinished=False,
                                   seconds=12.5,denied=0,vendor_bytes=5))
        self.assertEqual((refused['client'],refused['unfinished'],refused['denied']),('codex',True,2))
        self.assertNotIn('PRIVATE',json.dumps(result))
        self.assertNotIn(str(self.base),json.dumps(result))

    def test_broken_records_stay_unfinished(self):
        self.job('empty')
        self.job('garbled','{')
        self.job('odd',dict(state='PRIVATE',client='PRIVATE',seconds='PRIVATE',denied=True))
        self.job('lost',dict(state='running'))
        result = listing(self.root)
        self.assertEqual({row['name']:row['state'] for row in result['assignments']},
                         dict(empty='incomplete',garbled='incomplete',odd='unknown',lost='incomplete'))
        self.assertTrue(all(row['unfinished'] for row in result['assignments']))
        self.assertNotIn('PRIVATE',json.dumps(result))

    def test_symlinks_are_not_followed(self):
        outside = self.base/'outside'
        (outside/'vendor').mkdir(parents=True)
        (outside/'vendor/file').write_bytes(b'1234567')
        (outside/'status.json').write_text(json.dumps(dict(state='review')))
        (self.jobs/'linked').symlink_to(outside)
        job = self.job('indirect')
        (job/'status.json').symlink_to(outside/'status.json')
        (job/'work').symlink_to(outside)
        inner = self.job('inner',dict(state='review'))
        (inner/'work/vendor').mkdir(parents=True)
        (inner/'work/vendor/file').symlink_to(outside/'vendor/file')
        result = listing(self.root)
        rows = {row['name']:row for row in result['assignments']}
        self.assertEqual(result['skipped'],1)
        self.assertNotIn('linked',rows)
        self.assertEqual((rows['indirect']['state'],rows['indirect']['vendor_bytes']),('incomplete',None))
        self.assertEqual(rows['inner']['vendor_bytes'],0)

    def test_prepare_creates_a_detached_clean_clone(self):
        self.repository()
        (self.jobs/'task.txt').write_text('Brief')
        (self.root/'tracked').write_text('uncommitted\n')
        report = prepare('task',self.root,allow)
        work = self.jobs/'task/work'
        self.assertEqual((work/'tracked').read_text(),'committed\n')
        self.assertEqual(sp.check_output(['git','remote'],cwd=work,env=TOOL['ENV']),b'')
        self.assertEqual(report['state'],'prepared')
        row = listing(self.root)['assignments'][0]
        self.assertEqual((row['client'],row['state'],row['unfinished']),('codex','prepared',True))
        # A second preparation never replaces the first.
        with self.assertRaises(FileExistsError):
            prepare('task',self.root,allow)

    def test_refusals_create_nothing(self):
        (self.jobs/'task.txt').write_text('Brief')
        with self.assertRaises(sp.CalledProcessError):
            prepare('task',self.root,refuse)
        with self.assertRaises(ValueError):
            prepare('../task',self.root,allow)
        with self.assertRaises(ValueError):
            prepare('unbriefed',self.root,allow)
        self.assertEqual([path.name for path in self.jobs.iterdir()],['task.txt'])

    def test_failed_clone_is_kept_and_reported(self):
        (self.jobs/'task.txt').write_text('Brief')
        with self.assertRaises(sp.CalledProcessError):
            prepare('task',self.root,allow)
        row = listing(self.root)['assignments'][0]
        self.assertEqual((row['state'],row['unfinished']),('failed',True))

    def test_gate_requires_the_agents_scope(self):
        # Exercise the authority call without reading a real holder's private plan.
        watch = {'BUDGET': {'EFFORT': {'record_for': lambda root: {'scope': ['agents']}}}}
        with patch.object(sp,'run') as run, patch.object(runpy,'run_path',return_value=watch):
            TOOL['gate']()
        self.assertEqual(run.call_args.args[0][-1],'agents')
        self.assertTrue(run.call_args.kwargs['check'])

    def test_command_failure_hides_paths(self):
        def broken():
            raise OSError(str(self.base))
        output = io.StringIO()
        with patch.dict(TOOL['main'].__globals__,listing=broken), redirect_stdout(output), redirect_stderr(output):
            with self.assertRaises(SystemExit) as stopped:
                TOOL['main'](['list'])
        self.assertNotIn(str(self.base),str(stopped.exception.code)+output.getvalue())


if __name__ == '__main__':
    unittest.main()
