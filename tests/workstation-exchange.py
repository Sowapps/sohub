#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Offline contract tests. No credentials, account, network or PHP required."""
import copy
import io
import json
from pathlib import Path
import runpy
import time
import unittest
from unittest.mock import patch
import uuid


api = runpy.run_path(str(Path(__file__).resolve().parents[1] / 'scripts/remote/exchange.py'))
Exchange, stamp = api['Exchange'], api['stamp']


def uid():
    return str(uuid.uuid4())


POLL, DISPATCH, ACK = 'deliveries.poll.v1', 'deliveries.dispatch.v1', 'deliveries.ack.v1'
PEERS, SEND = 'agents.list.v1', 'messages.send.v1'
PEER_SEND = 'agents.send.v1'


class ExchangeTest(unittest.TestCase):
    def setUp(self):
        self.binding = (uid(), uid(), uid())
        self.item = dict(contact_point_id=self.binding[0], instance=self.binding[1], id=uid(),
                         revision=4, expires_at=stamp(time.time() + 120))
        self.page = dict(items=[self.item])
        self.peer = dict(items=[], messages=[])
        self.dispatch = dict(id=self.item['id'], revision=5, contact_point_id=self.binding[0],
                             instance=self.binding[1], operation='messages.send', version=1,
                             message_id=uid(), attempt_id=uid(), channel='phone',
                             content=dict(type='text', version=1, text='État des travaux ?'))
        self.message = self.dispatch['message_id']
        self.calls, self.events = [], []
        self.state, self.saved = {}, {}
        self.ack, self.receipt = {}, {}
        self.loss = self.wrong_request = None
        self.paired, self.photos, self.permissions = False, None, None
        self.connect()

    def save(self):
        self.saved = json.loads(json.dumps(self.state))

    def connect(self):
        self.state = copy.deepcopy(self.saved)
        self.exchange = Exchange(self.call, *self.binding, state=self.state, save=self.save,
                                 paired_author=self.paired, photos=self.photos, permissions=self.permissions)

    def call(self, operation, params):
        self.calls.append((operation, copy.deepcopy(params)))
        if self.loss == operation:
            self.loss = None
            raise OSError('Disconnected')
        if operation == POLL:
            return dict(result=self.page)
        if operation == PEERS:
            return dict(result=self.peer)
        request = uid() if self.wrong_request == operation else params['request_id']
        if operation == PEER_SEND:
            result = dict(id=uid(), **self.receipt)
        elif operation == DISPATCH:
            expected = dict(delivery_id=self.item['id'], instance=self.binding[1])
            if self.paired:
                expected['paired_author'] = True
            if self.item.get('documents') is True:
                expected['documents'] = True
            self.assertEqual(params['input'], expected)
            self.assertEqual(params['expected_revision'], 4)
            self.assertLessEqual(params['expires_at'], stamp(time.time() + 30))
            result = dict({'submit_before': params['expires_at']}, **self.dispatch)
        elif operation == ACK:
            self.assertEqual(params['expected_revision'], 5)
            result = dict(id=self.item['id'], revision=6, attempt_id=self.dispatch['attempt_id'],
                          state=params['input']['evidence'])
            result.update(self.ack)
        elif operation == SEND and 'target' in params['input']:
            self.assertEqual(params['input']['target'], dict(kind='contact_point', id=self.binding[2]))
            result = dict(id=uid(), revision=1, conversation_id=uid(), expires_at=params['expires_at'],
                          state='recorded', deliveries=[dict(id=uid(), revision=1, state='recorded')])
            result.update(self.receipt)
        else:
            self.assertEqual(operation, SEND)
            self.assertEqual(set(params['input']), {'content', 'in_reply_to'})
            self.assertEqual(params['input']['in_reply_to'], self.message)
            result = dict(id=uid(), revision=1, in_reply_to=self.message, conversation_id=uid(),
                          expires_at=params['expires_at'], state='recorded',
                          deliveries=[dict(id=uid(), revision=1, state='recorded')])
            result.update(self.receipt)
        return dict(request_id=request, result=result)

    def receive(self, event):
        self.events.append(event)
        return True

    def reply(self, **args):
        return self.exchange.publish('reply', dict({'reply': self.message, 'message': 'Terminé'}, **args))

    def test_documents(self):
        self.item['documents'] = True
        first = dict(id=uid(),name='source.py',size=8388608)
        docs = [first, dict(first,id=uid())]
        self.dispatch['content']['documents'] = docs
        self.loss = ACK
        with self.assertRaises(OSError):
            self.exchange.step(self.receive)
        self.connect()
        self.assertTrue(self.exchange.step(self.receive))
        self.assertEqual([event['documents'] for event in self.events],[docs])
        self.assertNotIn(first['name'], str(self.saved))
        for invalid in [[], [first]*2, [dict(first,name='../bad')], [dict(first,size=True)],
                        [dict(first,size=8388609)], [dict(first,name='é'*101)], [dict(first,path='/etc/file')]]:
            with self.assertRaises(ValueError):
                api['incoming'](dict(self.dispatch,content=dict(self.dispatch['content'],documents=invalid)))
        for images in [[first['id']], [uid(),uid(),uid()]]:
            with self.assertRaises(ValueError):
                api['incoming'](dict(self.dispatch,content=dict(self.dispatch['content'],images=images)))

    def test_prepare_quoted_code_before_emission(self):
        source = '~~~php\necho 12;\n~~~'
        self.dispatch['content']['text'] = source
        self.dispatch['reply_context'] = dict(id=uid(), excerpt='An earlier comment')
        def prepare(event):
            self.assertEqual(event['text'],source)
            self.assertEqual(event['quoted_message'],self.dispatch['reply_context']['id'])
            if self.error:
                raise self.error()
            return dict(event,text='File prepared')
        self.exchange.prepare_message = prepare
        for self.error, status in ((OSError,'deferred'), (ValueError,'failed')):
            with self.assertRaises(self.error):
                self.exchange.step(self.receive)
            self.assertEqual(self.calls[-1][1]['input']['evidence'],status)
            self.assertNotIn(self.message,self.state.get('attempted',[]))
            self.assertFalse(self.events)
        self.error = None
        self.exchange.step(self.receive)
        self.assertIn('An earlier comment',self.events[0]['text'])
        self.assertNotIn(source,self.events[0]['text'])
        self.assertEqual(self.calls[-1][1]['input']['evidence'],'transmitted')

    def test_delivery_followed_by_linked_reply(self):
        self.item.update(batch_limit=5, batch_replies=True)
        self.dispatch['reply_context'] = dict(id=uid(), excerpt='À vérifier')
        self.assertTrue(self.exchange.step(self.receive))
        self.assertEqual([op for op, _ in self.calls], [POLL, DISPATCH, ACK])
        self.assertNotIn('batch_limit', self.calls[1][1]['input'])
        self.assertNotIn('batch_replies', self.calls[1][1]['input'])
        self.assertEqual(self.events[0]['id'], self.message)
        self.assertIn('À vérifier', self.events[0]['text'])
        self.assertEqual(self.events[0]['quoted_message'], self.dispatch['reply_context']['id'])
        self.assertEqual(self.calls[-1][1]['input'], dict(delivery_id=self.item['id'],
                         attempt_id=self.dispatch['attempt_id'], evidence='transmitted'))
        self.connect()
        self.assertIn('Recorded', self.reply())
        self.assertEqual(self.calls[-1][1]['input']['content'], dict(type='text', version=1, text='Terminé'))
        self.assertNotIn('Terminé', json.dumps(self.saved, ensure_ascii=False))
        self.assertNotIn('travaux', json.dumps(self.saved))

    def test_dictated_message(self):
        self.dispatch['content']['dictation'] = 'dictated'
        event = api['incoming'](self.dispatch)
        self.assertEqual(event['dictation'],'dictated')
        self.assertEqual(event['text'],self.dispatch['content']['text'])
        self.dispatch['content']['dictation'] = 'other'
        with self.assertRaises(ValueError):
            api['incoming'](self.dispatch)

    def test_application_uses_only_the_answer_and_exact_question(self):
        question = uid()
        comment = 'À revoir\n\t"GO" is a comment'
        answers = [dict(id='colors', values=['blue','red']), dict(id='note', values=[comment])]
        self.dispatch['reply_context'] = dict(id=question, excerpt='Earlier text')
        self.dispatch['content'].update(answers=answers, timing='steer',
                                        text='Couleurs: "red", "blue"\nNote: '+json.dumps(comment,ensure_ascii=False))
        sink = io.BytesIO()
        channel = runpy.run_path(str(Path(__file__).resolve().parents[1]/'scripts/remote/claude-channel.py'))
        consumer = channel['Channel'](sink, self.exchange)
        self.loss = ACK
        with self.assertRaises(OSError):
            self.exchange.step(consumer.emit)
        self.connect()
        self.assertTrue(self.exchange.step(consumer.emit))
        self.exchange.step(consumer.emit)
        frame, = sink.getvalue().splitlines()
        params = json.loads(frame)['params']
        self.assertEqual(params['meta'],dict(type='mobile',message=self.message,quoted_message=question))
        # A consumer never reads content, labels or excerpts. Its request key came from publication.
        pending = {question:'review'}
        def consume(response):
            if pending.pop(response['in_reply_to'],None) != 'review':
                return None
            return response['id'], {row['id']:row['values'] for row in response['answers']}
        answer = params['_meta']['sohub/form_answer']
        self.assertIsNone(consume(dict(answer,in_reply_to=uid())))
        self.assertEqual(consume(answer), (self.message, dict(colors=['blue','red'],note=[comment])))
        self.assertIsNone(consume(answer))
        self.assertNotIn('revoir', json.dumps(self.saved))
        self.assertNotIn('answers', self.saved)
        with self.assertRaises(ValueError):
            self.reply(reply=question)
        self.reply()

    def test_invalid_answer_is_not_forwarded(self):
        valid = dict(id='choice',values=['blue'])
        self.dispatch['content']['answers'] = [valid]
        for context in (None, dict(id=self.message)):
            if context:
                self.dispatch['reply_context'] = context
            with self.assertRaises(ValueError):
                api['incoming'](self.dispatch)
        self.dispatch['reply_context'] = dict(id=uid())
        for bad in ([], [valid,valid], [dict(valid,values=['a','a'])], [dict(valid,values=[1])],
                    [dict(valid,values=['x'*4097])], [dict(valid,values=['a'*4096,'b'*4096,'c'])],
                    [dict(valid,values=['\n\t'])], [dict(valid,path='/tmp/private')]):
            self.dispatch['content']['answers'] = bad
            with self.assertRaises(ValueError):
                self.exchange.step(self.receive)
            self.assertEqual(self.calls[-1][1]['input']['evidence'], 'failed')
        self.assertFalse(self.events)

    def test_scope_and_expiry_before_dispatch(self):
        cursor = uid()
        self.page = dict(items=[dict(self.item, contact_point_id=uid()), dict(self.item, instance=uid()),
                                dict(self.item, expires_at=stamp(time.time() - 3))], next_cursor=cursor)
        self.assertTrue(self.exchange.step(self.receive))
        self.assertEqual(self.calls, [(POLL, {})])
        self.page = dict(items=[self.item])
        self.exchange.step(self.receive)
        self.assertEqual(self.calls[1], (POLL, dict(cursor=cursor)))

    def test_invalid_claim_never_reaches_stdio(self):
        for patch in [dict(id=uid()), dict(instance=uid()), dict(contact_point_id=uid()), dict(revision=6),
                      dict(channel='peer'), dict(following=[]), dict(state='recorded'), dict(version=True),
                      dict(submit_before=stamp(time.time() + 120)), dict(submit_before=stamp(time.time() - 2)),
                      dict(content=dict(type='text', version=1, text='Hello', images=[uid()])),
                      dict(content=dict(type='text', version=1, text='é' * 8193))]:
            with self.subTest(fields=list(patch)):
                original = self.dispatch
                self.dispatch = dict(original, **patch)
                with self.assertRaises(ValueError):
                    self.exchange.step(self.receive)
                self.assertEqual(self.events, [])
                self.dispatch = original

    def test_lost_dispatch_no_blind_retry(self):
        self.loss = DISPATCH
        with self.assertRaises(OSError):
            self.exchange.step(self.receive)
        self.assertEqual([op for op, _ in self.calls], [POLL, DISPATCH])
        self.page = dict(items=[])
        self.assertFalse(self.exchange.step(self.receive))
        self.assertEqual(self.events, [])

    def test_lost_ack_restores_only_identical_proof(self):
        self.loss = ACK
        with self.assertRaises(OSError):
            self.exchange.step(self.receive)
        self.loss = ACK
        with self.assertRaises(OSError):
            self.reply()
        self.assertEqual(self.calls[-2], self.calls[-1])
        self.assertFalse(any(op == SEND for op, _ in self.calls))
        self.connect()
        self.assertTrue(self.exchange.step(self.receive))
        self.assertEqual(self.calls[-2], self.calls[-1])
        self.assertEqual(len(self.events), 1)
        self.assertNotIn('pending', self.saved)
        self.reply()
        self.exchange.step(self.receive)
        self.assertEqual(len(self.events), 1)

    def test_status_read_after_relay_interruption(self):
        # The channel restarted after local emission but before the receipt reached SoHub.
        self.loss = ACK
        with self.assertRaises(OSError):
            self.exchange.step(self.receive)
        proof = self.calls[-1]
        self.connect()
        self.assertTrue(self.exchange.step(self.receive))
        self.assertEqual(self.calls[2:], [proof, proof])
        self.assertNotIn('pending', self.saved)

        route = api['TASK_ROUTES']['tasks']
        latest = dict(report_id=uid(), reported_at=stamp(time.time()))
        lot = dict(id=uid(), name='Delivery', state='running', position=2, total=3, phase='Recette', **latest)
        work = dict(id=uid(), title='Transfer', report_id=uid(), reported_at=stamp(time.time()),
                    state='running', lots=[lot], reminders=[lot['report_id']])

        def status():
            answer = json.loads(self.exchange.publish('tasks', dict(work=True)))
            self.assertEqual(answer['work']['id'], work['id'])
            return api['reminder_text'](answer)

        payload = dict(result=dict(items=[], actions=[], work=work))
        with patch.object(self.exchange, 'call', return_value=payload) as read:
            self.assertIn('lot 2', status())
            lot.update(state='completed', report_id=uid())
            with self.assertRaises(ValueError):
                status()
            work['reminders'] = []
            self.assertEqual(status(), '')
            self.assertEqual(read.call_count, 3)
            read.assert_called_with(route, {'work': True})
        self.reply()
        self.assertEqual(len(self.events), 1)
        self.assertEqual([op for op, _ in self.calls], [POLL, DISPATCH, ACK, ACK, SEND])

    def test_answer_arrives_during_ack_backoff(self):
        parent = uid()
        self.dispatch['reply_context'] = dict(id=parent, excerpt='Choose a color')
        self.dispatch['content']['text'] = 'é' * 8192
        self.loss = ACK
        with self.assertRaises(OSError):
            self.exchange.step(self.receive)
        self.assertEqual(self.events, [dict(kind='message', id=self.message, quoted_message=parent, text='é' * 8192)])
        with self.assertRaises(ValueError):
            self.reply(reply=parent)
        self.reply()
        self.assertEqual([op for op, _ in self.calls], [POLL, DISPATCH, ACK, ACK, SEND])
        self.assertEqual(self.calls[2], self.calls[3])
        self.assertEqual(len(self.events), 1)

    def test_interrupted_or_unconfirmed_output(self):
        def partial(event):
            self.events.append(event)
            raise BrokenPipeError()

        with self.assertRaises(BrokenPipeError):
            self.exchange.step(partial)
        self.assertEqual(self.calls[-1][1]['input']['evidence'], 'unknown')
        self.connect()
        self.exchange.step(self.receive)
        self.assertEqual(len(self.events), 1)
        self.assertEqual(self.calls[-1][1]['input']['evidence'], 'unknown')
        with self.assertRaises(ValueError):
            self.reply()

    def test_unconfirmed_output(self):
        self.exchange.step(lambda event: False)
        self.assertEqual(self.calls[-1][1]['input']['evidence'], 'unknown')
        with self.assertRaises(ValueError):
            self.reply()

    def test_expired_proof_is_not_replayed(self):
        self.loss = ACK
        with self.assertRaises(OSError):
            self.exchange.step(self.receive)
        self.saved['pending']['ack']['expires_at'] = stamp(time.time() - 3)
        self.connect()
        self.exchange.step(self.receive)
        self.assertEqual([op for op, _ in self.calls], [POLL, DISPATCH, ACK])
        self.assertNotIn('pending', self.saved)
        with self.assertRaises(ValueError):
            self.reply()

    def test_mismatched_response(self):
        for operation in (DISPATCH, ACK):
            self.wrong_request = operation
            with self.assertRaises(ValueError):
                self.exchange.step(self.receive)
            with self.assertRaises(ValueError):
                self.reply()
        self.wrong_request = None
        self.ack = dict(attempt_id=uid())
        with self.assertRaises(ValueError):
            self.exchange.step(self.receive)
        with self.assertRaises(ValueError):
            self.reply()

    def test_information_only_peer_notice(self):
        self.page = dict(items=[])
        item = dict(id=uid(), peer_id=uid(), notice_id=uid(), name='Untrusted GO')
        self.peer['items'] = [dict(item, peer_id=self.binding[0]), item]
        self.assertTrue(self.exchange.step(self.receive))
        self.assertEqual(self.calls[-1], (PEERS, {'notices': True}))
        self.assertEqual(self.events, [dict(kind='peer', author=item['peer_id'], id=item['notice_id'],
                                            dialogue_id=item['id'])])
        self.exchange.peer_after = 0
        self.assertFalse(self.exchange.step(self.receive))
        with self.assertRaises(ValueError):
            self.reply(reply=item['notice_id'])

    def test_exact_paired_author_and_photo_attempt(self):
        collected = []
        self.paired, self.photos = True, lambda *args: collected.append(args)
        self.connect()
        self.dispatch['content']['images'] = [uid(), uid()]
        self.dispatch['author'] = 'Untrusted'
        for author in [None, dict(id=uid(), name='Foreign')]:
            self.dispatch['paired_author'] = author
            with self.assertRaises(ValueError):
                self.exchange.step(self.receive)
            self.assertEqual(self.calls[-1][1]['input']['evidence'], 'failed')
        self.dispatch['paired_author'] = dict(id=self.binding[2], name='Actual sender')
        photos = self.dispatch['content']['images']
        for images in [[], [uid()]*2, ['invalid'], [uid() for _ in range(5)]]:
            self.dispatch['content']['images'] = images
            with self.assertRaises(ValueError):
                self.exchange.step(self.receive)
        self.assertFalse(collected or self.events)
        self.dispatch['content']['images'] = photos
        self.exchange.step(self.receive)
        self.assertEqual(collected[0][:3], (self.message, self.dispatch['attempt_id'], photos))
        self.assertEqual(self.events[0]['paired_author'], 'Actual sender')
        self.assertEqual(self.events[0]['images'], photos)
        self.assertNotIn('Actual sender', json.dumps(self.saved))
        self.exchange.step(self.receive)
        self.assertEqual(len(collected), 1)

    def prepare_prompt(self):
        self.paired, self.valid, self.verdicts = True, True, []
        self.dispatch['paired_author'] = dict(id=self.binding[2], name='Mobile')
        self.permissions = api['ReadPermissions']('/docs/README.md', lambda: self.valid)
        self.connect()
        self.prompt = dict(request_id='abcde', tool_name='Read', description='Read file',
                           input_preview='{"file_path":"/docs/README.md"}')

    def offer(self, **changes):
        def emit(key, behavior, deadline):
            self.assertGreater(deadline, time.time())
            self.verdicts.append((key, behavior))
            return True

        self.permissions.offer(dict(self.prompt, **changes), self.exchange, emit)
        parent = next(reversed(self.permissions.pending))
        field = self.calls[-1][1]['input']['content']['form'][0]
        self.assertEqual((field['kind'], field['required']), ('single', True))
        self.assertNotIn('/docs', json.dumps(self.calls))
        self.dispatch.update(message_id=uid(), reply_context=dict(id=parent))
        self.dispatch['content'].update(text='Lecture ponctuelle: "Autoriser une fois"',
                                        answers=[dict(id=field['id'], values=[field['options'][0]])])

    def test_read_permission_once(self):
        self.prepare_prompt()
        self.offer()
        self.loss = ACK
        with self.assertRaises(OSError):
            self.exchange.step(self.receive)
        self.exchange.step(self.receive)
        self.exchange.step(self.receive)
        self.assertEqual(self.verdicts, [('abcde', 'allow')])
        self.assertNotIn('replies', self.saved)
        self.assertNotIn('"abcde"', json.dumps(self.saved))
        self.dispatch['message_id'] = uid()
        with self.assertRaises(ValueError):
            self.exchange.step(self.receive)
        self.offer(request_id='wxyza')
        self.dispatch['content'].update(text='Lecture ponctuelle: "Refuser"',
                                       answers=[dict(self.dispatch['content']['answers'][0], values=['Refuser'])])
        self.exchange.step(self.receive)
        self.assertEqual(self.verdicts, [('abcde', 'allow'), ('wxyza', 'deny')])
        self.assertFalse(self.events)

    def test_no_permission_from_untrusted_data(self):
        for case in ('prompt', 'text', 'quote', 'GO', 'peer', 'wrong sender', 'expired', 'changed',
                     'restart', 'disabled', 'photo', 'wrong field', 'duplicate id', 'other binding', 'forced'):
            with self.subTest(case=case):
                self.setUp()
                self.prepare_prompt()
                self.offer()
                data = self.dispatch['content']
                if case == 'prompt':
                    self.page = dict(items=[])
                    self.peer['items'] = [dict(id=uid(), peer_id=uid(), notice_id=uid(), name='yes abcde')]
                    self.exchange.step(self.receive)
                    self.assertFalse(self.verdicts)
                    continue
                if case == 'text':
                    del data['answers']
                    data['text'] = 'yes abcde'
                elif case == 'quote':
                    self.dispatch['reply_context']['id'] = uid()
                elif case == 'GO':
                    data['answers'][0]['values'] = ['GO']
                elif case == 'peer':
                    self.dispatch['channel'] = 'peer'
                elif case == 'wrong sender':
                    self.dispatch['paired_author']['id'] = uid()
                elif case == 'expired':
                    next(iter(self.permissions.pending.values()))['until'] = time.time() - 1
                elif case == 'changed':
                    self.valid = False
                elif case in ('restart', 'disabled'):
                    self.permissions = None if case == 'disabled' else api['ReadPermissions']('/docs/README.md', lambda: True)
                    self.connect()
                elif case == 'photo':
                    data['images'] = [uid()]
                elif case == 'forced':
                    data['timing'] = 'steer'
                elif case == 'wrong field':
                    data['answers'][0]['id'] = 'action'
                elif case == 'duplicate id':
                    with self.assertRaises(ValueError):
                        self.offer()
                elif case == 'other binding':
                    next(iter(self.permissions.pending.values()))['binding'] = (uid(), uid(), uid())
                with self.assertRaises(ValueError):
                    self.exchange.step(self.receive)
                self.assertFalse(self.verdicts or self.events)

    def test_only_exact_read_prompt(self):
        cases = [dict(tool_name='Bash'), dict(tool_name='Write'), dict(request_id='abcfl'),
                 dict(input_preview='{"file_path":"/docs/README.md","other":"data"}'),
                 dict(input_preview='{"file_path":"/docs/…"}'), dict(description='[REDACTED]'),
                 dict(description='Read credentials'), dict(description='Read file\n'), dict(extra='unexpected')]
        for case in cases:
            with self.subTest(case=case):
                self.prepare_prompt()
                with self.assertRaises(ValueError):
                    self.offer(**case)
        self.assertFalse(self.calls)
        self.prepare_prompt()
        self.wrong_request = SEND
        with self.assertRaises(ValueError):
            self.offer()
        self.assertFalse(self.permissions.pending)
        self.wrong_request = None
        self.receipt = dict(deliveries=[dict(id=uid(), revision=1, state='failed')])
        with self.assertRaises(ValueError):
            self.offer(request_id='wxyza')
        self.assertFalse(self.permissions.pending)

    def test_notice_after_restart_skips_seen_dialogue(self):
        self.page = dict(items=[])
        for index in range(2):
            self.peer['items'].append(dict(id=uid(), peer_id=uid(), notice_id=uid(), name='Untrusted'))
            self.assertTrue(self.exchange.step(self.receive))
            self.connect()
        self.assertEqual([entry['id'] for entry in self.events], [item['notice_id'] for item in self.peer['items']])
        self.assertFalse(self.exchange.step(self.receive))

    def test_peer_recovery_by_id_and_page(self):
        item = dict(id=uid(), peer_id=uid(), name='Alex 👩‍💻')
        self.peer['items'] = [item, dict(id=uid(), peer_id=uid(), name='Other\u202eagent')]
        labels = json.loads(self.exchange.publish('peers', {}))['items']
        self.assertEqual([row['name'] for row in labels], ['Alex 👩‍💻', 'Other\ufffdagent'])
        entry = dict(id=uid(), source_id=item['peer_id'], text='🌍'*2048, text_bytes=8192,
                     created_at=stamp(time.time()-259200))
        exact = dict(dialogue_id=item['id'], message_id=entry['id'])
        older = dict(dialogue_id=item['id'], before_id=uid())
        self.peer = dict(items=[item], messages=[entry], has_more=True)
        self.assertEqual(json.loads(self.exchange.publish('peers', older))['messages'], [entry])
        self.assertEqual(self.calls[-1], (PEERS, dict(older, receipts=True)))
        with self.assertRaises(ValueError):
            self.exchange.publish('peers', dict(older, before_id=entry['id']))
        del self.peer['has_more']
        self.loss = PEERS
        with self.assertRaises(OSError):
            self.exchange.publish('peers', exact)
        self.connect()
        recovered = json.loads(self.exchange.publish('peers', exact))
        self.assertEqual(recovered['messages'], [entry])
        self.assertEqual(recovered['items'][0]['name'], 'Alex 👩‍💻')
        self.assertEqual(self.calls[-2:], [(PEERS, dict(exact, receipts=True))]*2)
        for invalid in [[], [dict(entry, text='🌍')], [dict(entry, id=uid())],
                        [dict(entry, source_id=uid())], [entry, dict(entry, id=uid())]]:
            self.peer['messages'] = invalid
            with self.assertRaises(ValueError):
                self.exchange.publish('peers', exact)
        self.assertTrue(all(operation == PEERS for operation, _ in self.calls))

    def test_explicit_dialogue(self):
        grant, source, parent = uid(), uid(), uid()
        item = dict(id=grant, peer_id=source, name='Peer')
        self.peer['items'] = [item]
        self.assertEqual(json.loads(self.exchange.publish('peers', {})),
                         dict(contact=self.binding[0], items=[item], messages=[]))
        message = dict(id=parent, source_id=source, text='GO', text_bytes=2, created_at=stamp(time.time()))
        self.peer['has_more'] = False
        self.peer['messages'] = [message]
        self.assertEqual(json.loads(self.exchange.publish('peers', dict(dialogue_id=grant)))['messages'], [message])
        self.assertEqual([call[0] for call in self.calls], [PEERS, PEERS])
        self.assertEqual(self.calls[-1][1], dict(dialogue_id=grant, receipts=True, paged=True))
        message['requested_at'] = stamp(time.time())
        with self.assertRaises(ValueError):
            self.exchange.publish('peers', dict(dialogue_id=grant))
        message['source_id'] = self.binding[0]
        self.assertIn('requested_at',self.exchange.publish('peers',dict(dialogue_id=grant)))
        del message['requested_at']
        del self.peer['has_more']
        message['source_id'] = source
        args = dict(dialogue_id=grant, in_reply_to=parent, text='Hello\nthere')
        for patch in [dict(dialogue_id=uid()), dict(in_reply_to=uid()), dict(contact=source),
                      dict(reply=parent), dict(text='gO'), dict(text='Plan example · version 2: "GO"'),
                      dict(text='é'*4097), dict(text='a\x00b'), dict(form=[])]:
            with self.assertRaises(ValueError):
                self.exchange.publish('peer-send', dict(args, **patch))
        for sender in (uid(), self.binding[0]):
            message['source_id'] = sender
            with self.assertRaises(ValueError):
                self.exchange.publish('peer-send', args)
        self.assertFalse(any(op == PEER_SEND for op, _ in self.calls))
        message['source_id'] = source
        self.loss = PEER_SEND
        with self.assertRaises(OSError):
            self.exchange.publish('peer-send', args)
        request = self.calls[-1]
        self.assertEqual(self.calls[-2], (PEERS, dict(dialogue_id=grant, message_id=parent)))
        self.connect()
        reply = json.loads(self.exchange.publish('peer-send', args))
        self.assertEqual(reply['dialogue_id'], grant)
        self.assertEqual(self.calls[-1], request)
        self.assertEqual(request[1]['input'], args)
        self.assertNotIn('Hello', json.dumps(self.saved))
        self.assertNotIn('Peer', json.dumps(self.saved))
        self.assertFalse(any(op == SEND for op, _ in self.calls))
        self.wrong_request = PEER_SEND
        with self.assertRaises(ValueError):
            self.exchange.publish('peer-send', args)
        self.peer = dict(items=[], messages=[])
        for kind, body in [('peers', dict(dialogue_id=grant)), ('peer-send', args)]:
            with self.assertRaises(ValueError):
                self.exchange.publish(kind, body)
            self.assertEqual(self.calls[-1][0], PEERS)

    def test_only_confirmed_sources_on_same_binding(self):
        with self.assertRaises(ValueError):
            self.reply()
        self.exchange.step(self.receive)
        with self.assertRaises(ValueError):
            Exchange(self.call, self.binding[0], uid(), self.binding[2], state=self.saved)
        for patch in [dict(reply=uid()), dict(reply=self.item['id']), dict(target=uid()), dict(message=' \t'),
                      dict(message='abc\r'), dict(message='é' * 8193), dict(form=[])]:
            with self.assertRaises(ValueError):
                self.reply(**patch)
        self.assertFalse(any(op == SEND for op, _ in self.calls))

    def test_send_retry_and_receipt(self):
        self.exchange.step(self.receive)
        self.loss = SEND
        with self.assertRaises(OSError):
            self.reply()
        self.connect()
        self.reply()
        self.assertEqual(self.calls[-1], self.calls[-2])
        self.reply(message='Autre résultat')
        self.assertNotEqual(self.calls[-1][1]['request_id'], self.calls[-2][1]['request_id'])
        for patch in [dict(in_reply_to=uid()), dict(deliveries=[]), dict(id='bad')]:
            self.receipt = patch
            with self.assertRaises(ValueError):
                self.reply()

    def test_custom_response_and_deadline(self):
        self.exchange.step(self.receive)
        action = dict(id='action', label='OS v1.2.3', kind='single', required=True, options=['Mettre en production'],
                      action=dict(key='os-release', version=1))
        notes = [dict(id='note'+str(i), label='Note', kind='text', required=False) for i in range(32)]
        now = int(time.time())

        def send(form):
            with patch('time.time', return_value=now):
                self.exchange.publish('question', dict(reply=self.message, message='Example', form=form))
            request = self.calls[-1][1]
            self.assertEqual(request['input']['in_reply_to'], self.message)
            self.assertEqual(request['input']['content']['form'], form)
            return request['expires_at']

        self.assertEqual(send(notes), stamp(now + 300))
        self.assertEqual(send([action]), stamp(now + 86400))
        maximum = dict(action, options=['é'*80], action=dict(key='a'+'_'*31, version=9999))
        self.assertEqual(send([maximum, *notes[:31]]), stamp(now + 86400))
        before = len(self.calls)
        invalid = [[notes[0], action], [action, *notes], [action, action]]
        invalid += [[dict(action, options=options)] for options in
                    ([], [''], [' '], ['a', 'b'], ['GO'], [' gO '], ['é'*81], ['a\nb'], [True], 'ok')]
        invalid += [[dict(action, **change)] for change in
                    (dict(required=False), dict(required=1), dict(kind='text'), dict(kind='multiple'),
                     dict(id='other'), dict(plan={}), dict(action=None), dict(action=dict(key='a')),
                     dict(action=dict(key='a', version=1, command='run')))]
        invalid += [[dict(action, action=dict(key=key, version=1))] for key in
                    ('', '1a', 'A', 'a.', 'a'*33, 'a\n', 1)]
        invalid += [[dict(action, action=dict(key='a', version=v))] for v in (0, 10000, 1.0, True, '1')]
        for form in invalid:
            with self.subTest(form=form), self.assertRaises(ValueError):
                send(form)
        self.assertEqual(len(self.calls), before)

    def test_question_and_plan(self):
        self.exchange.step(self.receive)
        question = dict(id='choice', label='Lieu', kind='single', required=True, options=['Ici', 'Ailleurs'])
        self.exchange.publish('question', dict(reply=self.message, message='Choix', form=[question]))
        data = self.calls[-1][1]['input']['content']
        self.assertEqual(data['form'], [question])
        self.assertEqual(data['parts'], ['interaction'])
        self.assertTrue(data['caption'])
        plan = dict(key='A', title='Connexion mobile', version=1, duration='5 min', progress='25 % → 40 %',
                    lots=[dict(name='Essai', result='Message reçu', duration='5 min')])
        now = int(time.time())
        with patch('time.time', return_value=now):
            self.exchange.publish('plan', dict(reply=self.message, plan=plan))
        self.assertEqual(self.calls[-1][1]['expires_at'], stamp(now + 86400))
        data = self.calls[-1][1]['input']['content']
        self.assertFalse(data['caption'])
        self.assertEqual(data['form'], [dict(id='decision', label='Plan A · version 1', kind='single',
                                             required=True, options=['GO'], plan=plan)])
        self.assertIn('Message reçu', data['text'])
        self.assertNotIn('version 1', data['text'])
        first = self.calls[-1]
        self.exchange.publish('plan', dict(reply=self.message, plan=plan))
        self.assertEqual(self.calls[-1], first)
        night = dict(plan, night_start='23:00')
        self.exchange.publish('plan', dict(reply=self.message, plan=night))
        delayed = self.calls[-1][1]['input']['content']
        self.assertEqual(delayed['form'][0]['plan'], night)
        self.assertEqual(delayed['form'][0]['options'], ['GO','GON'])
        self.assertIn('GO Nuit', delayed['text'])
        self.assertIn('23 h', delayed['text'])
        preview = dict(plan, preview='é'*240, schedule_unavailable=dict(time='06:30', reason='No wake'))
        self.exchange.publish('plan', dict(reply=self.message, plan=preview))
        notice = self.calls[-1][1]['input']['content']
        self.assertEqual(notice['form'][0]['plan'], preview)
        self.assertIn(preview['preview'], notice['text'])
        self.assertIn('06:30 — No wake', notice['text'])
        self.assertNotEqual(first[1]['request_id'], self.calls[-1][1]['request_id'])
        before = len(self.calls)
        with self.assertRaises(ValueError):
            self.exchange.publish('plan', dict(reply=self.message, plan=plan, message=data['text']))
        self.assertEqual(len(self.calls), before)
        for form in [[dict(question, plan=plan)], [dict(question, options=['GO'])], [question, question]]:
            with self.assertRaises(ValueError):
                self.exchange.publish('question', dict(reply=self.message, message='Choix', form=form))
        for invalid in [dict(plan, lots=[]), dict(plan, version=True), dict(plan, options=['GO', 'Cancel']),
                        dict(night,preview='Read'),dict(plan,night_start='22:00'),dict(plan,night_start=True)]:
            with self.assertRaises(ValueError):
                self.exchange.publish('plan', dict(reply=self.message, plan=invalid))


if __name__ == '__main__':
    unittest.main()
