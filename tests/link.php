<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

// An approved test binding. No tmux session or production credential is used.
$poll = 'deliveries.poll.v1';
$dispatch = 'deliveries.dispatch.v1';
$ack = 'deliveries.ack.v1';
$f->api('phone', $poll, 403, code: 'forbidden');
$f->api('agent', $poll, 403, code: 'forbidden');
$f->api('host', 'devices.list.v1', 403, code: 'forbidden');
$pending = $f->api('host', $poll, 200)['result']['items'];
$delivery = $receipt['result']['deliveries'][0]['id'];
$f->check(count($pending) === 1 && $pending[0]['id'] === $delivery && !isset($pending[0]['content']), 'Pending references only');
$try = [
    'request_id' => $f->id('dispatch'), 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 60),
    'expected_revision' => 1,
    'input' => ['delivery_id' => $delivery, 'instance' => $f->id('agent.run')],
];
$changed = $try;
$changed['input']['instance'] = $f->id('replacement');
$f->api('host', $dispatch, 404, $changed, 'not_found');
$f->api('phone', $dispatch, 403, $try, 'forbidden');
$f->api('host', $dispatch, 409, ['expected_revision' => 5] + $try, 'stale_revision');
$f->api('host', $dispatch, 410, ['expires_at' => '2025-01-01T00:00:00Z'] + $try, 'expired');
$f->sql("UPDATE host_binding SET instance_id = ? WHERE context_id = ?", [$f->id('replacement'), $f->id('host')]);
$f->api('host', $dispatch, 404, $try, 'not_found');
$f->sql("UPDATE host_binding SET instance_id = ? WHERE context_id = ?", [$f->id('agent.run'), $f->id('host')]);
$f->sql("DELETE FROM allowed_contact WHERE context_id = ?", [$f->id('phone')]);
$f->api('host', $dispatch, 404, $try, 'not_found');
$f->check($f->api('host', $poll, 200)['result']['items'] === [], 'Removed grant hides all pending references');
$f->sql('INSERT INTO allowed_contact VALUES (?, ?, ?)', [$f->id('home'), $f->id('phone'), $f->id('agent.point')]);
$f->check(!$f->sql('SELECT count(*) FROM delivery_attempt')->fetchColumn(), 'Refusals before any handoff');

// A provider must never be able to retarget an accepted message by
// refreshing the same context in place under a different authority.
foreach (['client_id', 'session_id', 'delegation_id', 'represented_id', 'channel'] as $column) {
    $old = $f->sql("SELECT $column FROM access_context WHERE id = ?", [$f->id('phone')])->fetchColumn();
    $change = $column === 'represented_id' ? $f->id('second') : $f->id('different-context');
    $f->sql("UPDATE access_context SET $column = ? WHERE id = ?", [$change, $f->id('phone')]);
    $f->check($f->api('host', $poll, 200)['result']['items'] === [], 'Changed sender binding hidden');
    $f->api('host', $dispatch, 403, $try, 'forbidden');
    $f->sql("UPDATE access_context SET $column = ? WHERE id = ?", [$old, $f->id('phone')]);
}
$f->sql("UPDATE contact_point SET capabilities = '[]' WHERE id = ?", [$f->id('agent.point')]);
$f->check(!$f->api('host', $poll, 200)['result']['items'], 'No reference after text capability withdrawal');
$f->api('host', $dispatch, 409, $try, 'unsupported_capability');
$f->sql("UPDATE contact_point SET capabilities = '[\"text.receive.v1\"]' WHERE id = ?", [$f->id('agent.point')]);

require __DIR__.'/queue.php';
$competing = compete($f, $schema, array_fill(0, 5, $try), 'deliveries.dispatch');
$statuses = array_column($competing, 0);
sort($statuses);
$f->check($statuses === [200, 200, 200, 200, 202], 'Only one concurrent dispatch can read the content');
foreach ($competing as [$status, $wire]) {
    $payload = json_decode($wire, true, flags: JSON_THROW_ON_ERROR)['result'];
    if ($status === 202) {
        $first = $payload;
    } else {
        $f->check(!isset($payload['content']) && !isset($payload['submit_before']), 'No replay in concurrent attempts');
    }
}
$f->check($first['content'] == $write['input']['content'] && $first['channel'] === 'phone'
    && $first['message_id'] === $id && $first['instance'] === $f->id('agent.run'), 'One authorized handoff');
$f->check($f->api('host', $poll, 200)['result']['items'] === [], 'No redispatch while unresolved');
$worker->reconcile();
$f->check($count() === 0, 'No repair after possible handoff');
$repeat = $f->api('host', $dispatch, 200, $try)['result'];
$f->check(!isset($repeat['content']) && !isset($repeat['submit_before']) && $repeat['attempt_id'] === $first['attempt_id'],
    'A repeated dispatch is not a second authorization');
$f->api('host', $dispatch, 409, ['expected_revision' => 2] + $try, 'request_conflict');
$second = ['request_id' => $f->id('second-attempt'), 'expected_revision' => 2] + $try;
$f->api('host', $dispatch, 409, $second, 'stale_revision');
$report = [
    'request_id' => $f->id('defer'), 'expires_at' => $try['expires_at'], 'expected_revision' => 2,
    'input' => ['delivery_id' => $delivery, 'attempt_id' => $first['attempt_id'], 'evidence' => 'deferred'],
];
$forged = $report;
$forged['input']['evidence'] = 'read';
$f->api('host', $ack, 400, $forged, 'invalid_input');
$f->api('agent', $ack, 403, $report, 'forbidden');
$f->check($f->api('host', $ack, 200, $report)['result']['revision'] === 3, 'Explicit pre-write deferral');
$f->check($f->api('host', $ack, 200, $report)['result']['revision'] === 3, 'Duplicate evidence ignored');
$f->check($f->api('host', $poll, 200)['result']['items'][0]['revision'] === 3, 'Recoverable deferred attempt');
$f->check($count() === 1, 'Only an attested pre-write deferral requeues work');
$second['expected_revision'] = 3;
$handoff = $f->api('host', $dispatch, 202, $second)['result'];
$f->check($handoff['attempt_id'] !== $first['attempt_id'] && $handoff['revision'] === 4, 'Fresh attempt');
$f->api('host', $ack, 409, ['request_id' => $f->id('stale-report'), 'expected_revision' => 4] + $report, 'stale_revision');

// A disconnect after a possible effect must never put the body back into circulation.
$f->sql("UPDATE delivery_attempt SET submit_before = now() - interval '1 second' WHERE id = ?", [$handoff['attempt_id']]);
$f->check($f->api('phone', $get, 200)['result']['deliveries'][0]['state'] === 'unknown', 'Unknown after timeout');
$f->check($health->inspect()['deliveries']['uncertain'] === 1, 'Unresolved effects visible before repair');
$worker->reconcile();
$f->check($f->api('phone',$get,200)['result']['deliveries'][0]['revision']===$handoff['revision'],
    'An observation timeout must preserve the attempt revision for a delayed acknowledgement');
$f->check($f->api('host', $poll, 200)['result']['items'] === [], 'An uncertain submission stays blocked');
$report['request_id'] = $f->id('uncertain');
$report['expected_revision'] = 4;
// The proof of an earlier attempt says nothing about this one. A proof of this very attempt is in messages.php.
$f->api('host', $ack, 409, $report, 'stale_revision');
$report['input']['attempt_id'] = $handoff['attempt_id'];
$report['input']['evidence'] = 'unknown';
$f->api('host', $ack, 200, $report);
$report['input']['evidence'] = 'transmitted';
$f->api('host', $ack, 409, $report, 'request_conflict');
$report['request_id'] = $f->id('late');
$report['expected_revision'] = 5;
$f->check($f->api('host', $ack, 200, $report)['result']['state'] === 'transmitted', 'Attested late observation');
$f->check($f->sql('SELECT count(*) FROM delivery_attempt')->fetchColumn() === 2, 'No third attempt');

require __DIR__.'/local_delivery.php';
