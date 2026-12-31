# @author Florent HAZARD <f.hazard@sowapps.com>
"""No live transport or usage data in these checks."""
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
import runpy
import tempfile
import sys
import time
import io
from contextlib import redirect_stderr
import unittest
from unittest.mock import patch
import uuid

api = runpy.run_path(str(Path(__file__).resolve().parents[1]/'scripts/dev/budget.py'))


class Budget(unittest.TestCase):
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
    def test_overlap_failure_and_retry(self):
        state = dict(spent=0, development=30, running={}, runs=[])
        begin, finish = clock['begin'], clock['finish']
        one, deadline, _ = begin(state, 10, 'first', 1)
        two, other, _ = begin(state, 13, 'second', 1)
        self.assertEqual(deadline, other)
        finish(state, 18, one, 1)
        finish(state, 22, two, 0)
        self.assertEqual(state['spent'], 12)
        self.assertRaises(ValueError, clock['forecast'], state, 23, ['a','b'], dict(a=10,b=10))
        retry, end, _ = begin(state, 55, 'first', 2)
        self.assertEqual(end, 73)
        finish(state, 68, retry, 1)
        self.assertRaises(ValueError, begin, state, 81, 'first', 1)
        self.assertEqual(state['spent'], 25)

    def test_real_stop(self):
        messages = io.StringIO()
        with redirect_stderr(messages):
            result = clock['supervise']([sys.executable,'-IB','-c','import time; time.sleep(30)'],
                                        time.monotonic()+.2, .2)
        self.assertEqual(result, 124)
        self.assertIn('80%', messages.getvalue())
        self.assertIn('incomplete', messages.getvalue())

    def test_ledger(self):
        with tempfile.TemporaryDirectory() as folder:
            path = Path(folder)
            record = dict(plan='P', baseline='A', review=dict(started=1))
            with clock['ledger'](path, record) as state:
                state['development'] = 2
            with clock['ledger'](path, record) as state:
                self.assertEqual(state['development'], 2)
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

    def test_group_exit(self):
        from unittest.mock import Mock, call
        import signal
        with patch('os.killpg') as send, patch('time.sleep'):
            clock['stop_group'](Mock(pid=321))
        self.assertEqual(send.call_args_list, [call(321,signal.SIGTERM),call(321,signal.SIGKILL)])
        self.assertRaises(SystemExit, clock['interrupted'],signal.SIGTERM,None)


if __name__ == '__main__':
    unittest.main()
