<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Http\Mcp\Transport;
use Sowapps\SoHub\Infrastructure\Database;
use Sowapps\SoHub\Infrastructure\McpSessions;
use Sowapps\SoHub\Protocol\Operation;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Uid\Uuid;

$mcp = new Transport($f->registry, $identity, new McpSessions(new Database($db)), []);
$tool = function (string $secret, Operation $op, array $arguments, int $status = 200) use ($mcp, $f): array {
    $meta = ['io.modelcontextprotocol/protocolVersion' => '2026-07-28',
        'io.modelcontextprotocol/clientCapabilities' => (object) []];
    $response = $mcp->handle(Request::create('/mcp', 'POST', server: [
        'HTTP_AUTHORIZATION' => 'Bearer '.$secret, 'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json, text/event-stream', 'HTTP_MCP_PROTOCOL_VERSION' => '2026-07-28',
        'HTTP_MCP_METHOD' => 'tools/call', 'HTTP_MCP_NAME' => $op->tool(),
    ], content: json_encode(['jsonrpc' => '2.0', 'id' => 42, 'method' => 'tools/call',
        'params' => ['_meta' => $meta, 'name' => $op->tool(), 'arguments' => (object) $arguments]], JSON_THROW_ON_ERROR)));
    $f->check($response->getStatusCode() === $status, 'MCP status '.$response->getStatusCode());
    return json_decode($response->getContent() ?: '{}', true, flags: JSON_THROW_ON_ERROR)['result'] ?? [];
};
$active = $call(Operation::Register, ['instance' => $f->id('live.run')] + $registration, bearer: $key);
$text = fn (string $value) => ['type' => 'text', 'version' => 1, 'text' => $value];
$message = $call(Operation::Send, ['target' => ['kind' => 'contact_point', 'id' => $active['contact_point_id']],
    'content' => $text('Check the test')], 202);
$reply = ['request_id' => $f->id('reply'), 'expires_at' => $f->ids['write_time'],
    'input' => ['in_reply_to' => $message['id'], 'content' => $text('Synthetic reply')]];
$f->check($tool($active['credential'], Operation::Send, $reply)['isError'], 'No reply to pending input');
$direct = $reply;
$direct['input'] = ['target' => ['kind' => 'contact_point', 'id' => $f->id('phone.point')],
    'content' => $text('Unsolicited')];
$f->check($tool($active['credential'], Operation::Send, $direct)['isError'], 'No independent outgoing message');

// Simulate the input boundary only. This is not a terminal or phone receipt.
$effect = function (Operation $operation, array $input, int $revision, ?string $bearer,
    ?int $expected = null) use ($api, $f): array {
    $door = $bearer ? $api : $f->api;
    $result = $door->handle(Request::create($operation->path(), 'POST', server: [
        'HTTP_AUTHORIZATION' => 'Bearer '.($bearer ?? 'test-api-mobile-link'), 'CONTENT_TYPE' => 'application/json',
    ], content: json_encode(['request_id' => (string) Uuid::v7(), 'expected_revision' => $revision,
        'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 20), 'input' => $input], JSON_THROW_ON_ERROR)));
    $f->check($result->getStatusCode() === ($expected ?? ($operation === Operation::Dispatch ? 202 : 200)), $operation->value.' '.$result->getStatusCode());
    return json_decode($result->getContent(), true, flags: JSON_THROW_ON_ERROR)['result'] ?? [];
};
$simulate = function (array $sent, string $instance, ?string $bearer) use ($effect, $f) {
    $delivery = $sent['deliveries'][0];
    $dispatch = $effect(Operation::Dispatch, ['delivery_id' => $delivery['id'], 'instance' => $instance],
        $delivery['revision'], $bearer);
    $f->check($dispatch['message_id'] === $sent['id'], 'Only the assigned message');
    $effect(Operation::Acknowledge, ['delivery_id' => $delivery['id'], 'attempt_id' => $dispatch['attempt_id'],
        'evidence' => 'transmitted'], $dispatch['revision'], $bearer);
};
$f->sql("UPDATE access_context SET expires_at = now() + interval '10 seconds' WHERE id = ?", [$active['id']]);
$effect(Operation::Dispatch, ['delivery_id' => $message['deliveries'][0]['id'], 'instance' => $f->id('live.run')],
    $message['deliveries'][0]['revision'], $key, 403);
$f->sql("UPDATE access_context SET expires_at = ? WHERE id = ?", [$until, $active['id']]);
if (in_array('--window', $argv, true)) require __DIR__.'/automatic-cancel.php';
$simulate($message, $f->id('live.run'), $key);
$answer = $tool($active['credential'], Operation::Send, $reply)['structuredContent']['result'];
$copy = $tool($active['credential'], Operation::Send, $reply)['structuredContent']['result'];
$f->check($copy['id'] === $answer['id'] && $answer['in_reply_to'] === $message['id'], 'Retry links one reply');
$grant('phone', Operation::Inbox);
$grant('phone', Operation::Receive);
$filter = ['contact_point_id' => $active['contact_point_id']];
$f->check(!$call(Operation::Inbox, $filter)['items'], 'No competing web claim on a host binding');
$f->sql("UPDATE host_binding SET revoked_at = now() WHERE context_id = ?", [$f->id('mobile-link')]);
$incoming = $call(Operation::Inbox, $filter)['items'][0];
$f->check($incoming['text'] === 'Synthetic reply' && $incoming['message_id'] === $answer['id'], 'Browser decodes reply');
require __DIR__.'/push.php';
$beforeReceipt = $call(Operation::History, [])['items'];
$f->check(!isset($beforeReceipt[1]['answered']), 'Hub registration is not a browser receipt');
$ack = ['delivery_id' => $incoming['id']];
$call(Operation::Receive, $ack, 404, revision: $incoming['revision'] + 1);
$call(Operation::Receive, $ack, revision: $incoming['revision']);
$f->check(!$call(Operation::Inbox, $filter)['items'], 'Receipt clears work');

$history = $call(Operation::History, [])['items'];
$f->check(($history[1]['answered']??false) && !isset($history[0]['answered']), 'Only the parent has an answer');
$f->check(count($history) === 2 && $history[0]['content']['text'] === 'Synthetic reply'
    && $history[0]['in_reply_to'] === $history[1]['id'], 'Web history receives one correlated reply');
$f->check(isset($history[0]['received_at'],$history[1]['transmitted_at'],$history[1]['received_at'])
    && !isset($history[0]['transmitted_at'],$history[0]['original_request_id'])
    && $history[1]['created_at']===$message['created_at'], 'Only attested delivery events and the original creation time');
