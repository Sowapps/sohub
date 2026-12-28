#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Offline contract tests. No credentials, account, network or PHP required."""
import copy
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
        self.connect()

    def save(self):
        self.saved = json.loads(json.dumps(self.state))

    def connect(self):
        self.state = copy.deepcopy(self.saved)
        self.exchange = Exchange(self.call, *self.binding, state=self.state, save=self.save)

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
        if operation == DISPATCH:
            self.assertEqual(params['input'], dict(delivery_id=self.item['id'], instance=self.binding[1]))
            self.assertEqual(params['expected_revision'], 4)
            self.assertLessEqual(params['expires_at'], stamp(time.time() + 30))
            result = dict({'submit_before': params['expires_at']}, **self.dispatch)
        elif operation == ACK:
            self.assertEqual(params['expected_revision'], 5)
            result = dict(id=self.item['id'], revision=6, attempt_id=self.dispatch['attempt_id'],
                          state=params['input']['evidence'])
            result.update(self.ack)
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

    def test_delivery_followed_by_linked_reply(self):
        self.dispatch['reply_context'] = dict(id=uid(), excerpt='À vérifier')
        self.assertTrue(self.exchange.step(self.receive))
        self.assertEqual([op for op, _ in self.calls], [POLL, DISPATCH, ACK])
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
        before = len(self.calls)
        with self.assertRaises(ValueError):
            self.exchange.publish('plan', dict(reply=self.message, plan=plan, message=data['text']))
        self.assertEqual(len(self.calls), before)
        for form in [[dict(question, plan=plan)], [dict(question, options=['GO'])], [question, question]]:
            with self.assertRaises(ValueError):
                self.exchange.publish('question', dict(reply=self.message, message='Choix', form=form))
        for invalid in [dict(plan, lots=[]), dict(plan, version=True), dict(plan, options=['GO', 'Cancel'])]:
            with self.assertRaises(ValueError):
                self.exchange.publish('plan', dict(reply=self.message, plan=invalid))


if __name__ == '__main__':
    unittest.main()
