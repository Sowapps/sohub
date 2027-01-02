<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Protocol\Fault;
use Sowapps\SoHub\Protocol\Json;

foreach (['{"text":"a","text":"b"}', '{"outer":[{"x":true,"\u0078":1}]}', '{"0":{},"0":2}'] as $wire) {
    try {
        Json::object($wire);
        throw new RuntimeException('Accepted a duplicate member.');
    } catch (Fault $fault) {
        $f->check($fault->reason === 'invalid_input', 'Duplicate key detection');
    }
}
$escaped = ['one' => ['x' => '"}, {["name":4]', 'y' => '\\'], 'two' => ['x' => '{}']];
$f->check(Json::object(json_encode($escaped, JSON_THROW_ON_ERROR))->one->x === $escaped['one']['x'], 'Escaped text');
$f->api('phone', 'messages.send.v1', 413, str_repeat(' ', 131073), 'too_large');

$f->sql("ALTER TABLE delivery_work ADD CONSTRAINT queue_failure CHECK (false) NOT VALID");
$f->api('phone', 'messages.send.v1', 503, $f->write('queue-failure'), 'unavailable');
$f->sql('ALTER TABLE delivery_work DROP CONSTRAINT queue_failure');
$f->check(!$f->sql('SELECT count(*) FROM message_audit')->fetchColumn(), 'Queue failure rolls back audit and intent');
$f->sql("ALTER TABLE message_audit ADD CONSTRAINT simulated_failure CHECK (false) NOT VALID");
$f->api('phone', 'messages.send.v1', 503, $f->write('interrupted'), 'unavailable');
$f->sql('ALTER TABLE message_audit DROP CONSTRAINT simulated_failure');
foreach (['message', 'delivery', 'conversation', 'message_audit'] as $table) {
    $f->check($f->sql("SELECT count(*) FROM $table")->fetchColumn() === 0, 'Rollback includes '.$table);
}

$f->sql("UPDATE contact_point SET capabilities = '[]' WHERE id = ?", [$f->id('agent.point')]);
$unsupported = $f->api('phone', 'messages.send.v1', 409, $f->write('no-capability'), 'unsupported_capability');
$f->check($unsupported['error']['reason']==='unsupported','An incompatible target has a remedy');
$f->sql("UPDATE contact_point SET capabilities = '[\"text.receive.v1\"]' WHERE id = ?", [$f->id('agent.point')]);
$f->sql('UPDATE access_context SET expires_at = now() WHERE id = ?', [$f->id('limited')]);
$f->api('limited', 'devices.list.v1', 403, code: 'forbidden');
$f->sql("UPDATE membership SET enabled = false WHERE actor_id = ?", [$f->id('service')]);
$f->api('phone', 'messages.send.v1', 404, $f->write('disabled'), 'not_found');
$f->api('agent', 'contacts.list.v1', 403, code: 'forbidden');
$f->sql("UPDATE membership SET enabled = true WHERE actor_id = ?", [$f->id('service')]);
$f->api('agent', 'contacts.list.v1', 403, code: 'forbidden');
$f->api('host', 'deliveries.poll.v1', 403, code: 'forbidden');
// Only this shared test fixture is reset for subsequent independent cases.
$f->sql("UPDATE access_context SET revoked_at = NULL, session_id = gen_random_uuid() WHERE actor_id = ?",
    [$f->id('service')]);
$f->sql("UPDATE organization SET enabled = false WHERE id = ?", [$f->id('home')]);
$f->api('phone', 'devices.list.v1', 403, code: 'forbidden');
$f->sql("UPDATE organization SET enabled = true WHERE id = ?", [$f->id('home')]);

foreach ([['1', 400], ['+2', 400], ['999999999999999999999', 413]] as [$length, $status]) {
    $request = \Symfony\Component\HttpFoundation\Request::create('/api/v1/messages.send.v1', 'POST', server: [
        'HTTP_AUTHORIZATION' => 'Bearer test-api-phone', 'CONTENT_TYPE' => 'application/json',
        'CONTENT_LENGTH' => $length,
    ], content: '{}');
    $f->check($f->api->handle($request)->getStatusCode() === $status, 'Invalid or excessive content length');
}
$oversized = fopen('php://temp', 'w+b');
fwrite($oversized, str_repeat(' ', 4 * Json::MAX_BYTES));
$request = \Symfony\Component\HttpFoundation\Request::create('/api/v1/messages.send.v1', 'POST', server: [
    'HTTP_AUTHORIZATION' => 'Bearer test-api-phone', 'CONTENT_TYPE' => 'application/json',
], content: $oversized);
$f->check($f->api->handle($request)->getStatusCode() === 413 && ftell($oversized) === Json::MAX_BYTES + 1,
    'Bounded stream even without a length header');
fclose($oversized);

$f->sql("ALTER TABLE audit_event ADD CONSTRAINT event_failure CHECK (false) NOT VALID");
$f->api('phone', 'messages.send.v1', 503, $f->write('event-failure'), 'unavailable');
$f->sql("ALTER TABLE audit_event DROP CONSTRAINT event_failure");
$f->check(!$f->sql('SELECT count(*) FROM message')->fetchColumn(), 'Audit failure rolls back message acceptance');
