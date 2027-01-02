# @author Florent HAZARD <f.hazard@sowapps.com>
"""Replay synthetic counters without reading a real conversation or launching a client."""
import json
import os
from pathlib import Path
import runpy
import tempfile
import unittest
from unittest.mock import patch
import uuid

tool = runpy.run_path(str(Path(__file__).resolve().parents[1]/'scripts/dev/effort.py'))
stamp = '2026-01-02T10:00:00Z'
start = tool['instant'](stamp)
metric = dict(input_tokens=42, cached_input_tokens=40, output_tokens=3)
claude = dict(input_tokens=2, cache_creation_input_tokens=6, cache_read_input_tokens=23, output_tokens=8)


def record(kind, **data):
    return json.dumps(dict(timestamp=stamp, type=kind, payload=data)) + '\n'


class Accounting(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.root = Path(tmp.name).resolve()
        self.scope = self.root/'local/supervisor'
        self.scope.mkdir(parents=True)
        self.meta = dict(plan='M', holder='codex', approval='GO', review={})
        self.owner = str(uuid.uuid4())
        (self.scope/'thread').write_text(self.owner)
        self.logs = self.root/'.codex/sessions/2026/01/02'
        self.logs.mkdir(parents=True)
        env = patch.dict(os.environ, {'CODEX_THREAD_ID':self.owner,'CODEX_HOME':str(self.root/'.codex')})
        env.start()
        self.addCleanup(env.stop)
        self.log = self.session(self.owner)
        self.reply = record('token_usage_record',thread_id=self.owner,response_id='one',usage=metric)

    def session(self, key, parent=None):
        path = self.logs/('rollout-2026-'+key+'.jsonl')
        path.write_text(record('session_meta',id=key,timestamp=stamp,parent_thread_id=parent))
        return path

    def append(self, text):
        with self.log.open('a') as out:
            out.write(text)

    def report(self):
        return tool['collect'](self.root,self.meta,start,start+20,home=self.root)

    def test_isolation_and_mirrors(self):
        spawn = record('response_item',type='function_call',name='spawn_agent',call_id='child')
        self.append(self.reply*2 + spawn + record('event_msg',type='token_count',
                    info=dict(total_token_usage={'total_tokens':45},last_token_usage=metric)))
        for parent in (self.owner, str(uuid.uuid4())):
            child = str(uuid.uuid4())
            with self.session(child,parent).open('a') as out:
                out.write(self.reply)
                out.write(record('token_usage_record',thread_id=child,response_id='two',usage=metric))
        report = self.report()
        self.assertEqual(report['gaps'],[])
        self.assertEqual(report['missions'],1)
        self.assertEqual(report['total'],dict(calls=2,input=84,fresh=4,cached=80,output=6,total=90))

    def test_reused_child_bounded_by_response_not_spawn(self):
        self.append(self.reply)
        child = str(uuid.uuid4())
        old = '2026-01-01T10:00:00Z'
        for key in (child, str(uuid.uuid4())):
            path = self.session(key,self.owner)
            folder = self.logs.with_name('01')
            folder.mkdir(exist_ok=True)
            usage = record('token_usage_record',thread_id=key,response_id='old',usage=metric)
            text = (path.read_text()+usage).replace(stamp,old)
            if key == child:
                text += usage.replace('old','new')*2
                text += usage.replace(stamp,'2026-01-02T10:01:00Z')
            path.unlink()
            (folder/path.name).write_text(text)
        self.meta['review']['missions'] = 1
        self.assertEqual(self.report()['gaps'],[])
        self.assertEqual(self.report()['delegated']['calls'],1)

    def test_lot_timing_does_not_duplicate_parallel_responses(self):
        self.append(self.reply)
        for second in (1,2,3,4):
            self.append(self.reply.replace('one',str(second)).replace('00Z',f'0{second}Z'))
        events = [('start',1),('start',2),('finish',1),('finish',2)]
        (self.scope/'M.events.jsonl').write_text(''.join(
            json.dumps(dict(status=op,lot=lot,at=start+i))+'\n'
            for i,(op,lot) in enumerate(events,1)))
        report = tool['collect'](self.root,self.meta,start,start+20,home=self.root,lots=True)
        self.assertEqual({k:v['calls'] for k,v in report['lots'].items()},
                         {'outside':2,'1':1,'parallel':1,'2':1})
        self.assertEqual(sum(r['fresh'] for r in report['lots'].values()),10)

    def test_missing_and_invalid(self):
        self.append(record('response_item',type='function_call',name='spawn_agent',call_id='absent'))
        self.append(record('token_usage_record',thread_id=self.owner,response_id='two',
                           usage={**metric,'cached_input_tokens':43}))
        self.append(self.reply.replace(stamp,'2026-01-02T09:59:59Z'))
        self.assertIn('mission count mismatch',self.report()['gaps'])
        self.assertIn('missing Codex counter',self.report()['gaps'])
        self.assertEqual(self.report()['total']['calls'],0)

    def test_delivery_is_a_start_and_empty_log_is_visible(self):
        log = self.scope/'M.events.jsonl'
        log.touch()
        self.append(self.reply)
        def collect():
            return tool['collect'](self.root,self.meta,start,start+20,home=self.root,lots=True)
        self.assertIn('missing lot boundaries',collect()['gaps'])
        log.write_text(json.dumps(dict(status='delivery',lot=3,at=start))+'\n'
                       +json.dumps(dict(status='finish',lot=3,at=start+10))+'\n')
        report = collect()
        self.assertEqual(report['gaps'],[])
        self.assertEqual(report['lots']['3']['calls'],1)

    def test_fast_path_skips_only_known_old_native_records(self):
        def native(line):
            return json.dumps(json.loads(line),separators=(',',':'))+'\n'
        self.append(native(self.reply.replace(stamp,'2026-01-02T09:59:59.999Z'))+
                    native(self.reply)+self.reply.replace('one','two'))
        self.assertEqual(self.report()['total']['calls'],2)

    def test_partial_and_legacy(self):
        self.append(record('event_msg',type='token_count',info=dict(
            total_token_usage={'total_tokens':45},last_token_usage=metric))*2 + self.reply[:-2])
        result = self.report()
        self.assertEqual(result['total']['calls'],1)
        self.assertIn('partial line',result['gaps'])
        self.assertIn('legacy snapshot estimate',result['gaps'])

    def test_counter_only_compaction(self):
        self.append(self.reply + record('token_usage_record',thread_id=self.owner,
                                        response_id='summary',usage=metric))
        self.assertEqual(self.report()['total']['total'],90)

    def test_equal_counts_different_coverage(self):
        self.append(record('event_msg',type='token_count',info=dict(
            total_token_usage={'total_tokens':45},last_token_usage=metric)))
        self.append(record('token_usage_record',thread_id=self.owner,response_id='two',
                           usage={**metric,'output_tokens':16}))
        result = self.report()
        self.assertIn('unmatched snapshots',result['gaps'])
        self.assertEqual(result['total']['total'],58)

    def test_wrong_owner(self):
        with patch.dict(os.environ,CODEX_THREAD_ID=str(uuid.uuid4())):
            with self.assertRaises(ValueError):
                self.report()

    def test_claude_stream_blocks(self):
        self.meta['holder']='claude'
        (self.scope/'claude-thread').write_text(self.owner)
        path = self.root/'.claude/projects/project'/(self.owner+'.jsonl')
        path.parent.mkdir(parents=True)
        item=dict(type='assistant',sessionId=self.owner,requestId='one',timestamp=stamp)
        path.write_text(''.join(json.dumps(dict(item,message=dict(usage={**claude,'output_tokens':n})))+'\n'
                                for n in (1,8)))
        self.assertEqual(self.report()['total'],dict(calls=1,fresh=8,cached=23,input=31,output=8,total=39))

        log = self.scope/'M.events.jsonl'
        log.write_text(json.dumps(dict(status='start',lot=1,at=start)))
        def observed():
            return tool['collect'](self.root,self.meta,start,start+20,home=self.root,lots=True)
        self.assertEqual(observed()['lots']['1']['output'],8)
        log.write_text(json.dumps(dict(status='finish',lot=1,at=start)))
        self.assertIn('inconsistent lot boundaries',observed()['gaps'])
        self.assertEqual(observed()['lots']['unallocated']['output'],8)

    def test_helper(self):
        self.append(self.reply)
        path = self.root/'local/assignments/reader/status.json'
        path.parent.mkdir(parents=True)
        path.write_text(json.dumps(dict(plan='M',client='claude',started=start,finished=start+5,state='review',usage=claude)))
        self.assertEqual(self.report()['missions'],1)
        self.meta['review']['claude_jobs']=['reader','reader']
        result = self.report()
        self.assertEqual(result['total']['total'],84)
        self.assertIn('Claude helper call count unavailable',result['gaps'])
        early = tool['collect'](self.root,self.meta,start,start+4,home=self.root)
        self.assertEqual(early['total']['total'],45)
        self.assertIn('assignment outside measurement window',early['gaps'])
        path.unlink()
        self.assertIn('missing assignment counters',self.report()['gaps'])

    def test_no_follow_and_no_content(self):
        self.append(self.reply)
        self.append(record('event_msg',type='user_message',message='private text'))
        self.assertNotIn('private text',json.dumps(self.report()))
        self.log.rename(self.root/'foreign')
        self.log.symlink_to(self.root/'foreign')
        with self.assertRaises(ValueError):
            self.report()


if __name__ == '__main__':
    unittest.main()
