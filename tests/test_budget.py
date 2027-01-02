# @author Florent HAZARD <f.hazard@sowapps.com>
"""No live transport or usage data in these checks."""
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
import runpy
import tempfile
import time
import io
from contextlib import redirect_stderr, redirect_stdout
import unittest
from unittest.mock import Mock, patch
import uuid

api = runpy.run_path(str(Path(__file__).resolve().parents[1]/'scripts/dev/budget.py'))


class Budget(unittest.TestCase):
    def test_lot_warning_does_not_change_plan_limits(self):
        lots = [dict(duration='1 h 00'),dict(duration='30 min'),dict(duration='0 h 30 min')]
        observed = dict(calls=4, fresh=410, output=0, cached=0)
        report = dict(gaps=[],total=observed,lots={'1':observed,'parallel':observed})
        result = api['lot_forecast'](report,self.budget,lots)
        self.assertEqual(result['lots']['1']['warnings'],['calls','fresh'])
        self.assertEqual(result['plan_warnings'],[])
        self.assertIsNone(result['lots']['2']['observed'])
        self.assertEqual(result['separate'],{'parallel':observed})
        self.assertEqual(sum(r['target']['calls'] for r in result['lots'].values()),10)
        report['lots']['unallocated'] = observed
        self.assertTrue(api['lot_forecast'](report,self.budget,lots)['gaps'])
        report.update(gaps=['partial'],total=dict(observed,calls=9))
        missing = api['lot_forecast'](report,self.budget,[dict(duration='later')])
        self.assertEqual(missing['gaps'],['partial','unsupported lot duration'])
        self.assertEqual(missing['observed'],report['lots'])
        self.assertEqual(missing['plan_warnings'],['calls'])

    def setUp(self):
        tree = tempfile.TemporaryDirectory()
        self.addCleanup(tree.cleanup)
        self.root = Path(tree.name).resolve()
        (self.root/'local/supervisor').mkdir(parents=True)
        self.contact = str(uuid.uuid4())
        self.budget = dict(calls=10, fresh=1000, output=100, percent=80, contact=self.contact)
        self.record = dict(approval='GO', plan='EX', scope=['mobile'], review=dict(budget=self.budget))
        self.usage = dict(plan='EX', gaps=[], total=dict(calls=7, fresh=700, cached=5000, output=60))
        self.posts = []

    def call(self, name, args):
        if name == 'sohub_status':
            status = 'Paired contact: '+self.contact+'\nFinal reply automatic. Separate update routing confirmed.'
            return dict(content=[dict(text=status)],isError=False)
        self.assertEqual(name,'sohub_post')
        self.posts.append(args)
        return dict(isError=False)

    def send(self, kind='alert', call=None):
        return api['publish'](self.root,self.record,'notice',kind,call or self.call,gate=lambda *_:None)

    def test_exact_threshold(self):
        message = api['message']
        self.assertIsNone(message(self.usage,self.budget,'alert'))
        for key in ('calls','output','fresh'):
            report = dict(self.usage, total={**self.usage['total'],key:self.budget[key]*8//10})
            self.assertIn('21 h 00–21 h 10',message(report,self.budget,'alert','21:00–21:10',2))
            self.assertIn('Seuil atteint — '+key,message(report,self.budget,'preview'))
            with self.assertRaises(ValueError):
                message(report,self.budget,'alert','tomorrow',0)
        self.assertFalse(self.posts)

    def test_mobile_updates_keep_measurements_private(self):
        self.usage['total']['calls'] = 8
        self.usage['gaps'] = ['Claude helper call count unavailable']
        for action in ('alert','report'):
            text = api['message'](self.usage,self.budget,action,'14:30')
            self.assertEqual(text,api['message'](self.usage,self.budget,action,'14:30',37))
            self.assertIn('Plan EX',text)
            self.assertIn('J’ai vérifié',text)
            self.assertIn('Je vais',text)
            self.assertIn('14 h 30',text)
            self.assertNotRegex(text,r'Suite|mission|appel|cache|token|Claude|%|8 / 10')
            with self.assertRaises(ValueError):
                api['message'](self.usage,self.budget,action)
        preview = api['message'](self.usage,self.budget,'preview')
        self.assertIn('8 / 10',preview)
        self.assertIn('Claude',preview)

    def test_unknown(self):
        self.usage.update(gaps=['no Codex responses'],total=dict.fromkeys(self.usage['total'],0))
        text = api['message'](self.usage,self.budget,'preview')
        self.assertIn('inconnu',text)
        self.assertNotIn('— 0',text)
        self.assertIsNone(api['message'](self.usage,self.budget,'alert'))

    def test_invalid_budget(self):
        for value in (True,0,'10',101):
            self.budget['percent'] = value
            with self.assertRaises(ValueError):
                api['settings'](self.record)

    def test_two_windows(self):
        with ThreadPoolExecutor(max_workers=2) as pool:
            outcomes = list(pool.map(self.send,('alert','alert')))
        self.assertEqual(sum(r.startswith('Accepted') for r in outcomes),1)
        self.send('report')
        self.send('report')
        self.assertEqual(len(self.posts),2)
        self.assertEqual(self.posts[0]['contact'],self.contact)
        self.assertNotEqual(self.posts[0]['request'],self.posts[1]['request'])

    def test_unconfirmed(self):
        def failed(name,args):
            result = self.call(name,args)
            if name == 'sohub_post':
                result['isError'] = True
            return result
        with self.assertRaises(ValueError):
            self.send(call=failed)
        self.assertIn('reserved', self.send())
        self.assertEqual(len(self.posts),1)

    def test_wrong_binding_or_scope(self):
        for field,value in (('scope',[]),('approval','pending'),('plan','../')):
            before = self.record[field]
            self.record[field] = value
            with self.assertRaises(ValueError):
                self.send()
            self.record[field] = before
        self.contact = str(uuid.uuid4())
        with self.assertRaises(ValueError):
            self.send()
        self.assertFalse(self.posts)

    def test_authority_lost_after_reservation(self):
        def gate(root,record):
            if record['approval'] != 'GO':
                raise ValueError()
        with patch('os.fsync', side_effect=lambda fd:self.record.update(approval='closed')):
            with self.assertRaises(ValueError):
                api['publish'](self.root,self.record,'notice','alert',self.call,gate=gate)
        self.assertFalse(self.posts)

    def test_symlink(self):
        (self.root/'local/supervisor/notices').symlink_to(self.root)
        with self.assertRaises(ValueError):
            self.send()
        self.assertFalse(self.posts)


clock = runpy.run_path(str(Path(__file__).resolve().parents[1]/'scripts/dev/check_time.py'))


class CheckTime(unittest.TestCase):
    def test_effort_per_contributor(self):
        state = dict(spent=0, development=0, running={}, runs=[])
        effort = clock['effort']
        effort(state, 20, 'lead', 8, 6)
        effort(state, 20, 'peer', 7, 9)
        self.assertEqual(state['development'], 15)
        self.assertEqual(clock['preparation_total'](state), 15)
        with redirect_stderr(io.StringIO()) as warnings:
            clock['analyze'](state, 20)
        self.assertIn('Preparation must stay below', warnings.getvalue())
        effort(state, 20, 'lead', 9, 6)
        with redirect_stderr(io.StringIO()) as warnings:
            clock['analyze'](state, 20)
        self.assertEqual(warnings.getvalue(), '')
        for dev, prep in [(8, 6), (9, 5), (15, 6)]:
            self.assertRaises(ValueError, effort, state, 20, 'lead', dev, prep)
        effort(state, 20, 'lead', 10, None)
        self.assertIsNone(clock['preparation_total'](state))

    def test_overlap_failure_and_retry(self):
        state = dict(spent=0, development=30, running={}, runs=[])
        clock['effort'](state, 40, 'lead', 30, 2)
        begin, finish = clock['begin'], clock['finish']
        one = begin(state, 10, 'first', 1, 'unit')
        two = begin(state, 13, 'second', 1, 'integration')
        self.assertIsNone(clock['durations'](state))
        finish(state, 18, one, 1)
        finish(state, 22, two, 0)
        self.assertEqual(state['spent'], 12)
        with redirect_stderr(io.StringIO()) as warnings, redirect_stdout(io.StringIO()) as out:
            clock['forecast'](state, 23, ['a','b'], dict(a=10,b=10))
            retry = begin(state, 55, 'first', 2, 'unit')
            finish(state, 68, retry, 0)
            extra = begin(state, 70, 'third', 7, 'functional')
            finish(state, 76, extra, 0)
            clock['report'](state, 77)
        self.assertIn('High projected runtime', warnings.getvalue())
        self.assertIn('Repeated groups 1', warnings.getvalue())
        self.assertEqual(out.getvalue().splitlines(), [
            'tests unitaires · 21.00 s', 'tests d’intégration · 9.00 s', 'tests fonctionnels · 6.00 s'])

    def test_recovery_effort(self):
        state = dict(development=1930, workers={'lead': dict(development=1930, preparation=610)},
                     carried={'lead': 2540})
        clock['effort'](state, 1, 'lead', 1931, 610)
        self.assertEqual(state['development'], 1931)
        self.assertRaises(ValueError, clock['effort'], state, 1, 'lead', 1932, 610)
        self.assertRaises(ValueError, clock['effort'], state, 1, 'new', 2, 0)
        self.assertRaises(ValueError, clock['effort'], state, 1, 'lead', 1930, 610)

    def test_omit_untrusted_archive(self):
        import os
        import sys
        env = clock['runner_environment']
        key = 'SOHUB_ARCHIVE_POOL'
        root = clock['DEV'].parents[1]
        with tempfile.TemporaryDirectory() as tmp, patch.dict(os.environ, {key:'foreign'}):
            parent = Path(tmp)
            (parent/'cwd').symlink_to(root)
            (parent/'exe').symlink_to(sys.executable)
            (parent/'cmdline').write_bytes(b'python3\0-IB\0scripts/dev/matrix.py\0release\0')
            self.assertIn(key, env(root, parent))
            (parent/'cmdline').write_bytes(b'python3\0-IB\0other.py\0')
            self.assertNotIn(key, env(root, parent))
            self.assertNotIn(key, env(root, parent/'absent'))

    def test_reserve_under_load(self):
        state = dict(spent=0, development=30, running={}, runs=[])
        reserve = clock['reservation']
        self.assertEqual(reserve(state, 1, 'a', 20, 1), 20)
        key = clock['begin'](state, 1, 'a', 20, 'unit')
        state['running'][key]['reserved'] = 20
        self.assertRaises(ValueError, reserve, state, 4, 'b', 1, 1)
        self.assertRaises(ValueError, reserve, state, 4, 'b', 10, 2)
        self.assertEqual(reserve(state, 4, 'b', 9, 2), 9)
        self.assertRaises(ValueError, reserve, state, 24, 'b', 7, 2)
        clock['finish'](state, 19, key, 1)
        self.assertRaises(ValueError, reserve, state, 20, 'a', 1, 2)
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder)
            record = dict(plan='P', baseline='A', review=dict(started=1))
            runner = clock['run']
            with patch.dict(runner.__globals__, supervise=Mock(return_value=0)) as methods:
                self.assertRaises(ValueError, runner, root, record, 'group', 1, 'unit', lambda: 1)
                methods['supervise'].assert_not_called()
                with clock['ledger'](root, record) as stored:
                    stored['development'] = 10
                self.assertEqual(runner(root, record, 'group', 1, 'unit', lambda: 1), 0)
                with clock['ledger'](root, record) as stored:
                    row, = stored['runs']
                    self.assertEqual((row['capacity'],row['reserved']), (1,1))
                (root/'P.superseded.json').touch()
                self.assertRaises(ValueError, runner, root, record, 'group', 1, 'unit', lambda: 1)

    def test_no_runtime_cutoff(self):
        with tempfile.TemporaryDirectory() as folder, redirect_stderr(io.StringIO()) as warnings:
            record = dict(plan='P', baseline='A', review=dict(started=1))
            def slow_failure(group):
                time.sleep(.02)
                return 3
            with patch.dict(clock['run'].__globals__, supervise=slow_failure):
                result = clock['run'](Path(folder), record, 'slow', 60, 'unit')
            self.assertEqual(result, 3)
            self.assertIn('High runtime', warnings.getvalue())
            with clock['ledger'](Path(folder), record) as state:
                self.assertGreaterEqual(clock['durations'](state)['unit'], .02)

    def test_script_boundary(self):
        import subprocess as sp
        with patch.object(sp, 'Popen') as launch:
            for name in ('bash -c true', '../provision.py', '-c', ''):
                self.assertRaises(ValueError, clock['supervise'], name)
            launch.assert_not_called()
            child = launch.return_value.__enter__.return_value
            child.wait.return_value = child.returncode = 0
            self.assertEqual(clock['supervise']('tooling'), 0)
            self.assertEqual(launch.call_args.args[0], ['bash','scripts/dev/checks.sh','tooling'])
            self.assertEqual(launch.call_args.kwargs['stdin'], sp.DEVNULL)
            self.assertTrue(launch.call_args.kwargs['start_new_session'])
            self.assertFalse(Path(launch.call_args.kwargs['env']['SOHUB_BROWSER_SCRATCH']).exists())

    def test_interrupted_profile(self):
        from contextlib import contextmanager
        roots = []
        @contextmanager
        def interrupted(*args, **kwargs):
            root = Path(kwargs['env']['SOHUB_BROWSER_SCRATCH'])
            roots.append(root)
            try:
                yield Mock(wait=Mock(side_effect=SystemExit(143)))
            finally:
                # A detached browser can still write after the shell's EXIT trap.
                (root/'profile').write_text('late')
        with patch.dict(clock['supervise'].__globals__, isolated_process=interrupted):
            self.assertRaises(SystemExit, clock['supervise'], 'message-phone')
        self.assertFalse(roots[0].exists())

    def test_unknown_history(self):
        legacy = dict(spent=16, development=3, running={}, runs=[dict(group='old', seconds=16)])
        self.assertIsNone(clock['preparation_total'](legacy))
        with redirect_stderr(io.StringIO()), redirect_stdout(io.StringIO()) as out:
            key = clock['begin'](legacy, 1, 'new', 1, 'functional')
            clock['finish'](legacy, 2, key, 0)
            clock['report'](legacy, 2)
        self.assertEqual(out.getvalue().count('indisponible'), 3)

    def test_ledger(self):
        with tempfile.TemporaryDirectory() as folder:
            path = Path(folder)
            record = dict(plan='P', baseline='A', review=dict(started=1))
            with clock['ledger'](path, record) as state:
                state['development'] = 2
                state['spent'] = 1
            with clock['ledger'](path, record) as state:
                self.assertEqual(state['development'], 2)
                state['runs'].append(dict(seconds=3, category='unit'))
                self.assertIsNone(clock['durations'](state))
            with self.assertRaises(ValueError), clock['ledger'](path, dict(record,baseline='B')):
                pass

    def test_low_quota_and_token_threshold(self):
        alerts = io.StringIO()
        with redirect_stderr(alerts):
            clock['cost_alerts'](dict(total=dict(fresh=80),gaps=[]), dict(fresh=100,percent=80),
                                 'codex · forge · 10080 min · 10% left\n'
                                 'claude · forge · 300 min · unknown now, last 90% left')
        self.assertIn('fresh', alerts.getvalue())
        self.assertIn('10% left', alerts.getvalue())
        self.assertIn('claude quota unknown', alerts.getvalue())

    def test_interruption_reaps_only_owned_runner(self):
        import os
        import signal
        with tempfile.TemporaryDirectory() as shared:
            unrelated = Path(shared) / 'prior'
            unrelated.touch()
            with self.assertRaises(SystemExit) as stopped:
                with clock['isolated_process'](['sleep', '10'], cwd=shared) as runner:
                    self.assertEqual(os.getpgid(runner.pid), runner.pid)
                    self.assertNotEqual(os.getpgrp(), runner.pid)
                    # Raise inside the owner. Never signal the calling terminal.
                    clock['interrupted'](signal.SIGTERM, None)
            self.assertEqual(stopped.exception.code, 143)
            self.assertIn(runner.returncode, (-signal.SIGTERM, -signal.SIGKILL))
            self.assertTrue(unrelated.is_file())

    def test_group_exit(self):
        from unittest.mock import Mock, call
        import signal
        with patch('os.killpg') as send, patch('time.sleep') as wait, \
                patch('os.waitid', side_effect=[None, None, object()]):
            clock['stop_group'](Mock(pid=321))
            self.assertEqual(wait.call_count, 2)
        self.assertEqual(send.call_args_list, [call(321,signal.SIGTERM),call(321,signal.SIGKILL)])
        self.assertRaises(SystemExit, clock['interrupted'],signal.SIGTERM,None)


if __name__ == '__main__':
    unittest.main()
