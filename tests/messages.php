<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

$write = $f->write('request');
$send = 'messages.send.v1';
$f->api('limited', $send, 403, $write, 'forbidden');
foreach (['{}', '[]', '{"request_id":1,"request_id":2}', '{"a":[{"text":1,"te\u0078t":2}]}', '{"input": null}'] as $bad) {
    $f->api('phone', $send, 400, $bad, 'invalid_input');
}
foreach ([
    ['actor' => 'fake'], ['input' => ['content' => ['version' => '1']]],
    ['input' => ['content' => ['type' => 'shell']]], ['input' => ['in_reply_to' => $f->id('unknown')]],
    ['input' => ['target' => ['kind' => 'device']]], ['input' => ['content' => ['text' => " \n"]]],
    ['input' => ['content' => ['text' => "\033[31m"]]], ['input' => ['content' => ['text' => str_repeat('é', 8193)]]],
    ['request_id' => 'invalid'], ['expires_at' => '2025-02-29T00:00:00Z'],
    ['expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 90000)],
] as $patch) {
    $f->api('phone', $send, 400, array_replace_recursive($write, $patch), 'invalid_input');
}
$f->api('phone', $send, 410, ['expires_at' => '2020-01-01T00:00:00Z'] + $write, 'expired');
foreach (['unknown', 'other.point', 'outsider.point', 'shared'] as $name) {
    $wrong = $write;
    $wrong['input']['target']['id'] = $f->id($name);
    $f->api('phone', $send, 404, $wrong, 'not_found');
}
$f->check($f->sql('SELECT count(*) FROM message')->fetchColumn() === 0, 'No side effects on rejection');
$receipt = $f->api('phone', $send, 202, $write);
$id = $receipt['result']['id'];
$f->check($receipt['result']['deliveries'][0]['state'] === 'recorded', 'No claim of delivery');
$replay = $write;
$replay['input']['content'] = array_reverse($write['input']['content']);
$f->check($f->api('phone', $send, 200, $replay) == $receipt, 'Replay returns same IDs');
$replay['input']['content']['text'] .= '.';
$f->api('phone', $send, 409, $replay, 'request_conflict');
$f->api('phone', $send, 409, $wrong, 'request_conflict');
foreach (['conversation', 'message', 'delivery', 'message_audit'] as $table) {
    $f->check($f->sql("SELECT count(*) FROM $table")->fetchColumn() === 1, 'Single '.$table);
}
$get = 'messages.get.v1?message_id='.$id;
$restore = 'messages.get.v1?original_request_id='.$write['request_id'];
$f->check($f->api('phone', $get, 200) === $f->api('phone', $restore, 200), 'Lost response recovery');
$f->api('outsider', $get, 404, code: 'not_found');
$f->api('other', $get, 404, code: 'not_found');
$f->api('agent', $restore, 404, code: 'not_found');
$f->check(!isset($f->api('agent', $get, 200)['result']['content']), 'Pending content hidden');
$reply = $f->write('reply', 'Done');
unset($reply['input']['target']);
$reply['input']['in_reply_to'] = $id;
$f->api('agent', $send, 404, $reply, 'not_found');

require __DIR__.'/link.php';
$inbox = $f->api('agent', $get, 200)['result'];
$f->check($inbox['content'] == $write['input']['content'], 'Text preserved');
$f->check($inbox['channel'] === 'phone', 'Server-owned channel');
$f->api('other', $send, 404, $reply, 'not_found');
$answered = $f->api('agent', $send, 202, $reply)['result'];
$f->check($answered['conversation_id'] === $inbox['conversation_id'] && $answered['in_reply_to'] === $id, 'Reply routing');
$f->check($f->api('phone', $get, 200)['result']['deliveries'][0]['state'] === 'received', 'Reply proves receipt');
$history = 'messages.list.v1?conversation_id='.$answered['conversation_id'];
$phoneHistory = $f->api('phone', $history, 200)['result']['items'];
$f->check(array_column($phoneHistory, 'id') === [$answered['id'], $id], 'Conversation in reverse order');
$f->check(!isset($phoneHistory[0]['content']) && !isset($phoneHistory[0]['channel']), 'No pending body in history');
$f->check($f->api('phone', $history.'&query=Done', 200)['result']['items'] === [], 'No pending search oracle');
$f->check($f->api('outsider', $history, 200)['result']['items'] === [], 'Tenant-isolated history');
$f->check($f->api('other', $history, 200)['result']['items'] === [], 'Nonparticipant cannot read the conversation');
$cursor = $f->api('agent', $history.'&limit=1', 200)['result']['next_cursor'];
$f->api('agent', 'messages.list.v1?cursor='.$cursor, 400, code: 'invalid_input');
$page = $f->api('agent', $history.'&cursor='.$cursor, 200)['result'];
$f->check(count($page['items']) === 1 && $page['items'][0]['id'] === $id && !isset($page['next_cursor']), 'History continuation');
$inbound = $f->api('mobile-link', $poll, 200)['result']['items'];
$f->check(count($inbound) === 1 && $inbound[0]['id'] === $answered['deliveries'][0]['id'], 'Only the phone reply');
$receive = [
    'request_id' => $f->id('inbound'), 'expected_revision' => $inbound[0]['revision'],
    'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 60),
    'input' => ['delivery_id' => $inbound[0]['id'], 'instance' => $inbound[0]['instance']],
];
$f->api('host', $dispatch, 404, $receive, 'not_found');
$copy = $f->api('mobile-link', $dispatch, 202, $receive)['result'];
$f->check($copy['message_id'] === $answered['id'] && $copy['content'] == $reply['input']['content']
    && $copy['channel'] === 'mcp', 'Simulated phone driver received the linked reply');
$f->check(!isset($f->api('phone', $history, 200)['result']['items'][0]['content']), 'Still awaiting evidence');
$f->api('mobile-link', $ack, 200, [
    'request_id' => $f->id('inbound-proof'), 'expected_revision' => $copy['revision'],
    'expires_at' => $receive['expires_at'],
    'input' => ['delivery_id' => $copy['id'], 'attempt_id' => $copy['attempt_id'], 'evidence' => 'transmitted'],
]);
$incoming = $f->api('phone', $history.'&query=done', 200)['result']['items'];
$f->check(count($incoming) === 1 && $incoming[0]['content']['text'] === 'Done' && $incoming[0]['direction'] === 'incoming'
    && $incoming[0]['contact_point_id'] === $f->id('agent.point'), 'Inbound answer and peer');
// Newer messages with another peer must not displace this conversation.
$f->sql('INSERT INTO allowed_contact VALUES (?, ?, ?)', [$f->id('home'), $f->id('phone'), $f->id('other.point')]);
$unrelated = $f->write('another-contact');
$unrelated['input']['target']['id'] = $f->id('other.point');
$f->api('phone', $send, 202, $unrelated);
$byPeer = 'messages.list.v1?contact_point_id=';
$peer = $byPeer.$f->id('agent.point');
$firstPage = $f->api('phone', $peer.'&limit=1', 200)['result'];
$f->check($firstPage['items'][0]['id'] === $answered['id'], 'Peer applied before pagination');
$f->sql('UPDATE person_access SET usable = false WHERE actor_id = ?', [$f->id('second')]);
$f->check(!$f->api('phone', $byPeer.$f->id('other.point'), 200)['result']['items'], 'Unusable account hidden');
$f->check(count($f->api('phone', 'contacts.list.v1', 200)['result']['items']) === 1, 'Unusable contact hidden');
$f->api('phone', $send, 404, $unrelated, 'not_found');
$continuation = '&cursor='.$firstPage['next_cursor'];
$f->api('phone', $byPeer.$f->id('other.point').$continuation, 400, code: 'invalid_input');
$f->check($f->api('phone', $peer.$continuation, 200)['result']['items'][0]['id'] === $id, 'Same peer next page');
$f->check($f->api('phone', $byPeer.$f->id('outsider.point'), 200)['result']['items'] === [], 'Unavailable peer');
$f->sql('DELETE FROM allowed_contact WHERE context_id = ? AND contact_id = ?', [$f->id('phone'), $f->id('other.point')]);
// Incomplete delivery stays ordered until the same executor proves withdrawal.
$staged = $f->api('phone',$send,202,$f->write('staged'))['result']['deliveries'][0]['id'];
$nextId = $f->api('phone',$send,202,$f->write('after-staged'))['result']['deliveries'][0]['id'];
$claim = $f->api('host',$dispatch,202,[
    'request_id'=>$f->id('staged-claim'),'expected_revision'=>1,'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',time()+60),
    'input'=>['delivery_id'=>$staged,'instance'=>$f->id('agent.run')]])['result'];
$proof = ['request_id'=>$f->id('no-proof'),'expected_revision'=>2,'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',time()+60),
    'input'=>['delivery_id'=>$staged,'attempt_id'=>$claim['attempt_id'],'evidence'=>'unknown']];
$f->api('host',$ack,200,$proof);
$f->check(!$f->api('host',$poll,200)['result']['items'],'Do not bypass an unresolved attempt');
$f->sql("UPDATE delivery_attempt SET submit_before = now() - interval '1 second' WHERE id = ?",[$claim['attempt_id']]);
$proof['request_id']=$f->id('withdrawal');
$proof['input']['evidence']='deferred';
$f->api('host',$ack,409,$proof,'stale_revision');
$proof['expected_revision']=3;
$f->check($f->api('host',$ack,200,$proof)['result']['state']==='recorded','A proven withdrawal returns the message to the queue');
$f->api('host',$ack,200,$proof);
$f->check($f->api('host',$poll,200)['result']['items'][0]['id']===$staged,'It leaves first, in its original order');
// Three times at most. A message that can never be typed must not hold the next ones for ever.
for ($i=1;$i<=3;$i++) {
    $revision = (int) $f->sql('SELECT revision FROM delivery WHERE id=?',[$staged])->fetchColumn();
    $claim = $f->api('host',$dispatch,202,['request_id'=>$f->id('again-'.$i),'expected_revision'=>$revision,
        'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',time()+60),'input'=>['delivery_id'=>$staged,'instance'=>$f->id('agent.run')]])['result'];
    // Too late for an ordinary deferral: this one is a proof.
    $f->sql("UPDATE delivery_attempt SET submit_before = now() - interval '1 second' WHERE id = ?",[$claim['attempt_id']]);
    $state = $f->api('host',$ack,200,['request_id'=>$f->id('again-proof-'.$i),'expected_revision'=>$claim['revision'],
        'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',time()+60),
        'input'=>['delivery_id'=>$staged,'attempt_id'=>$claim['attempt_id'],'evidence'=>'deferred']])['result']['state'];
    $f->check($state === ($i < 3 ? 'recorded' : 'failed'), 'Bounded return to the queue');
}
$f->check(array_column($f->api('host',$poll,200)['result']['items'],'id')===[$nextId],'Then the following input is released');
$pendingBeforeRemoval = $f->api('phone', $send, 202, $f->write('before-removal'))['result'];
$staleAttempt = [
    'request_id' => $f->id('stale-attempt'), 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 60),
    'expected_revision' => 1,
    'input' => ['delivery_id' => $pendingBeforeRemoval['deliveries'][0]['id'], 'instance' => $f->id('agent.run')],
];
$f->sql("UPDATE device SET revoked_at = clock_timestamp() WHERE id = ?", [$f->id('shared')]);
$f->check($f->api('phone', $history, 200)['result']['items'] === [], 'Revoked peer absent from history');
$f->api('agent', $send, 403, $reply, 'forbidden');
$f->api('phone', $send, 404, $write, 'not_found');
$f->api('phone', $get, 404, code: 'not_found');
$f->check($f->api('phone', 'contacts.list.v1', 200)['result']['items'] === [], 'Revoked target hidden');
$f->check($f->api('phone', 'contacts.list.v1?contact_point_id='.$f->id('agent.point'), 200)['result']['items'] === [],
    'Exact lookup cannot recover a revoked target');
// A newly authorized session with the same display name never inherits old deliveries.
$f->sql(<<<'SQL'
    INSERT INTO contact_point (id, organization_id, actor_id, instance_id, name, capabilities)
    VALUES (?, ?, ?, ?, 'Assistant', '["text.receive.v1"]')
    SQL, [$f->id('new.point'), $f->id('home'), $f->id('service'), $f->id('new.run')]);
$f->sql('INSERT INTO allowed_contact VALUES (?, ?, ?)', [$f->id('home'), $f->id('phone'), $f->id('new.point')]);
$f->sql('INSERT INTO host_binding (organization_id, context_id, target_id, instance_id) VALUES (?, ?, ?, ?)',
    [$f->id('home'), $f->id('host'), $f->id('new.point'), $f->id('new.run')]);
$f->api('host', $dispatch, 404, $staleAttempt, 'not_found');
$staleAttempt['input']['instance'] = $f->id('new.run');
$f->api('host', $dispatch, 404, $staleAttempt, 'not_found');
$worker->reconcile();
$f->check($f->api('host', $poll, 200)['result']['items'] === [], 'No transfer after replacement');
$f->api('phone', $send, 404, $write, 'not_found');
$f->sql("UPDATE access_context SET revoked_at = clock_timestamp() WHERE id = ?", [$f->id('phone')]);
$f->api('phone', 'devices.list.v1', 403, code: 'forbidden');
