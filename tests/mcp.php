<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Http\Mcp\Transport;
use Sowapps\SoHub\Infrastructure\Database;
use Sowapps\SoHub\Infrastructure\McpSessions;
use Symfony\Component\HttpFoundation\Request;

$mcp = new Transport($f->registry, $f, new McpSessions(new Database($db)), ['https://client.test']);
$post = function (array|string $wire, int $status = 200, array $headers = [], string $actor = 'phone') use ($mcp, $f) {
    $request = Request::create('/mcp', 'POST', server: $headers + [
        'HTTP_AUTHORIZATION' => 'Bearer test-mcp-'.$actor, 'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json, text/event-stream', 'HTTP_ORIGIN' => 'https://client.test',
    ], content: is_string($wire) ? $wire : json_encode($wire, JSON_THROW_ON_ERROR));
    $response = $mcp->handle($request);
    $f->check($response->getStatusCode() === $status,
        'MCP expected '.$status.' received '.$response->getStatusCode().' '.$response->getContent());
    $json = $response->getContent() === '' ? null : json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    return [$json, $response->headers->get('Mcp-Session-Id')];
};
$root = ['jsonrpc' => '2.0', 'id' => 42];
$client = ['name' => 'Test', 'version' => '1'];
$init = $root + ['method' => 'initialize', 'params' => [
    'protocolVersion' => '2025-11-25', 'capabilities' => (object) [], 'clientInfo' => $client,
]];
$post($init, 401, ['HTTP_AUTHORIZATION' => 'Bearer test-api-phone']);
$post($init, 403, ['HTTP_ORIGIN' => 'https://other.test']);
$post($init, 406, ['HTTP_ACCEPT' => 'application/json']);
$post($init, 415, ['CONTENT_TYPE' => 'text/plain']);
$post(str_repeat(" ", 131073), 413);
$f->check($post('{', 400)[0]['error']['code'] === -32700, 'RPC parse error');
$f->check($post('[]', 400)[0]['error']['code'] === -32600, 'RPC batch refused');
[$hello, $session] = $post($init);
$f->check($hello['result']['protocolVersion'] === '2025-11-25' && $session, 'Negotiated legacy dialogue');
$legacy = ['HTTP_MCP_PROTOCOL_VERSION' => '2025-11-25', 'HTTP_MCP_SESSION_ID' => $session];
$listing = $root + ['method' => 'tools/list'];
$post($listing, 404, $legacy);
$ready = ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'];
$post($ready, 404, $legacy, 'other');
$f->check($post($ready, 202, $legacy)[0] === null, 'Empty legacy notification response');
$legacyTools = $post($listing, 200, $legacy)[0]['result']['tools'];
$f->check(in_array('sohub_1_features_list_v1', array_column($legacyTools,'name'), true)
    && !array_diff(['sohub_1_messages_reactions_v1', 'sohub_1_messages_react_v1'], array_column($legacyTools, 'name')),
    'Legacy discovery includes reaction tools on a two-way conversation');
$args = ['name' => 'sohub_1_devices_list_v1', 'arguments' => ['limit' => 2]];
$call = $root + ['method' => 'tools/call', 'params' => $args];
$reference = $f->api('phone', 'devices.list.v1?limit=2', 200);
$f->check(($reference['result']['items'][0]['profile']['notifications'] ?? null) === 'denied',
    'MCP and API comparison includes the current device report');
$f->check($post($call, 200, $legacy)[0]['result']['structuredContent'] === $reference, 'Legacy and API parity');
$post(['jsonrpc' => '2.0', 'method' => 'notifications/cancelled', 'params' => ['requestId' => 42]], 202, $legacy);
$delete = Request::create('/mcp', 'DELETE', server: $legacy + ['HTTP_AUTHORIZATION' => 'Bearer test-mcp-phone']);
$f->check($mcp->handle($delete)->getStatusCode() === 204, 'Legacy session closed');
$post($call, 404, $legacy);

$meta = ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => (object) []];
$headers = ['HTTP_MCP_PROTOCOL_VERSION' => '2026-07-28', 'HTTP_MCP_METHOD' => 'tools/call', 'HTTP_MCP_NAME' => $args['name']];
$call['params']['_meta'] = $meta;
$direct = $post($call, 200, $headers)[0];
$f->check($direct['result']['structuredContent'] === $reference && $direct['id'] === 42
    && $direct['result']['resultType'] === 'complete', 'Modern first call without discovery or client info');
$f->check(json_decode($direct['result']['content'][0]['text'], true) === $reference, 'MCP text representation');
$other = $post($call, 200, $headers, 'other')[0]['result']['structuredContent'];
$f->check(!array_column($other['result']['items'], 'profile'), 'A second person cannot read the report through MCP');
foreach (['HTTP_MCP_NAME' => 'wrong', 'HTTP_MCP_METHOD' => 'tools/list', 'HTTP_MCP_PROTOCOL_VERSION' => '2025-11-25'] as $name => $bad) {
    $f->check($post($call, 400, [$name => $bad] + $headers)[0]['error']['code'] === -32020, 'Header disagreement');
}
$incomplete = $call;
unset($incomplete['params']['_meta']['io.modelcontextprotocol/clientCapabilities']);
$f->check($post($incomplete, 400, $headers)[0]['error']['code'] === -32602, 'Required capabilities');
$future = $call;
$future['params']['_meta']['io.modelcontextprotocol/protocolVersion'] = '2099-12-01';
$unsupported = $post($future, 400, ['HTTP_MCP_PROTOCOL_VERSION' => '2099-12-01'] + $headers)[0]['error'];
$f->check($unsupported['code'] === -32022 && count($unsupported['data']['supported']) === 2, 'No implicit downgrade');
$listing['params'] = ['_meta' => $meta + ['io.modelcontextprotocol/clientInfo' => $client]];
$listHeaders = ['HTTP_MCP_PROTOCOL_VERSION' => '2026-07-28', 'HTTP_MCP_METHOD' => 'tools/list'];
$f->check($post($listing, 200, $listHeaders)[0]['result']['tools'] === $legacyTools, 'Stable catalog');
$f->check($post($listing, 200, $listHeaders, 'limited')[0]['result']['tools'] === $legacyTools, 'Stable catalog despite limited rights');
foreach (['server/discover' => 200, 'nonexistent' => 404] as $method => $status) {
    $response = $post(['method' => $method] + $listing, $status, ['HTTP_MCP_METHOD' => $method] + $listHeaders)[0];
    $f->check($status === 404 ? $response['error']['code'] === -32601
        : isset($response['result']['capabilities']['tools']), 'Discovery and unsupported method');
}
$badArgs = $call;
$badArgs['params']['arguments']['limit'] = '2';
$f->check($post($badArgs, 200, $headers)[0]['result']['isError'], 'Operation input error is a tool error');
$f->sql("DELETE FROM allowed_operation WHERE context_id = ? AND operation = 'devices.list'", [$f->id('phone')]);
$blocked = $post($call, 200, $headers)[0]['result'];
$reason = json_decode($blocked['content'][0]['text'], true, flags:JSON_THROW_ON_ERROR)['error'];
$f->check($blocked['isError'] && $reason['reason'] === 'permission_required'
    && $reason['owner'] === 'owner' && $reason['remedy'], 'Cached tool refused with a non-identifying remedy');
foreach (['sohub_1_installation_locks_v1'=>'unsupported','unknown_v1'=>'unknown'] as $name=>$cause) {
    $absent = $call;
    $absent['params']['name'] = $name;
    $error = $post($absent, 400, ['HTTP_MCP_NAME'=>$name] + $headers)[0]['error'];
    $f->check($error['data']['reason'] === $cause, 'Distinguish unknown and unsupported');
}
$f->sql("INSERT INTO allowed_operation VALUES (?, 'devices.list', 1)", [$f->id('phone')]);

$f->sql("INSERT INTO request_budget (id, capacity, window_seconds) VALUES (?, 1, 30)", [$f->id('mcp-budget')]);
$f->sql("UPDATE access_context SET budget_id = ? WHERE id = ?", [$f->id('mcp-budget'), $f->id('phone')]);
$post($listing, 200, $listHeaders);
$post($call, 429, $headers);
$f->api('phone', 'devices.list.v1', 429, code: 'rate_limited');
$f->sql('UPDATE access_context SET budget_id = NULL WHERE id = ?', [$f->id('phone')]);
$f->sql('DELETE FROM request_budget WHERE id = ?', [$f->id('mcp-budget')]);
