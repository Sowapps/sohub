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

// Simulate the handoff exclusively inside the test fixture.
$f->sql("UPDATE delivery SET state = 'transmitted', revision = 2 WHERE message_id = ?", [$id]);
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
$f->sql("UPDATE delivery SET state = 'received', revision = 2 WHERE message_id = ?", [$answered['id']]);
$incoming = $f->api('phone', $history.'&query=done', 200)['result']['items'];
$f->check(count($incoming) === 1 && $incoming[0]['content']['text'] === 'Done' && $incoming[0]['direction'] === 'incoming'
    && $incoming[0]['contact_point_id'] === $f->id('agent.point'), 'Inbound answer and peer');
$f->sql("UPDATE device SET revoked_at = clock_timestamp() WHERE id = ?", [$f->id('shared')]);
$f->check($f->api('phone', $history, 200)['result']['items'] === [], 'Revoked peer absent from history');
$f->api('agent', $send, 403, $reply, 'forbidden');
$f->api('phone', $send, 404, $write, 'not_found');
$f->api('phone', $get, 404, code: 'not_found');
$f->check($f->api('phone', 'contacts.list.v1', 200)['result']['items'] === [], 'Revoked target hidden');
$f->sql("UPDATE access_context SET revoked_at = clock_timestamp() WHERE id = ?", [$f->id('phone')]);
$f->api('phone', 'devices.list.v1', 403, code: 'forbidden');
