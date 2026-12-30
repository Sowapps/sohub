<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Http\Mcp\Transport;
use Sowapps\SoHub\Infrastructure\Database;
use Sowapps\SoHub\Infrastructure\McpSessions;
use Sowapps\SoHub\Protocol\Fault;
use Sowapps\SoHub\Protocol\Operation;
use Symfony\Component\HttpFoundation\Request;

// Included from tests/access.php (--agents) after sessions.php.
$peerHost = $call(Operation::Enroll, $enroll)['credential'];
$session = fn (string $name) => $call(Operation::Register, ['name' => $name, 'valid_until' => $until,
    'sharing' => true, 'outbound' => true, 'thread_key' => hash('sha256', $name),
    'instance' => $f->id('peer.'.$name)], bearer: $peerHost);
[$a, $b, $c] = [$session('alpha'), $session('beta'), $session('gamma')];
[$one, $two, $three] = [$a['contact_point_id'], $b['contact_point_id'], $c['contact_point_id']];
$f->sql("UPDATE access_context SET channel = 'web' WHERE id IN (?, ?)", [$f->id('other'), $f->id('outsider')]);

$refused = function (callable $work, string $reason) use ($f): void {
    try {
        $work();
    } catch (Fault $fault) {
        $f->check($fault->reason === $reason, "Expected $reason, received $fault->reason");
        return;
    }
    throw new RuntimeException('Expected refusal: '.$reason);
};
$owner = fn (?array $input = null, string $who = 'phone') =>
    $f->registry->dialogues($f->id($who), $input === null ? null : (object) $input);
$list = fn (array $from, ?string $dialogue = null) => $f->registry->call($from['id'], Operation::Peers,
    (object) ($dialogue ? ['dialogue_id' => $dialogue] : []))->result;
$send = fn (array $from, string $dialogue, string $text, string $key, ?string $parent = null, ?string $expires = null) =>
    $f->registry->call($from['id'], Operation::PeerSend, (object) [
        'request_id' => $f->id($key), 'expires_at' => $expires ?? $f->ids['write_time'],
        'input' => (object) (['dialogue_id' => $dialogue, 'text' => $text] + ($parent ? ['in_reply_to' => $parent] : [])),
    ])->result['id'];
$phoneRows = fn () => $f->sql('SELECT (SELECT count(*) FROM message) + (SELECT count(*) FROM delivery)')->fetchColumn();
$notices = fn (array $from) => $f->registry->call($from['id'], Operation::Peers, (object) ['notices' => true])->result;
$before = $phoneRows();

$f->check($list($a) === ['items' => [], 'messages' => []], 'No dialogue without a grant');
// The fixture stores every operation for these contexts. None of that opens the peer tools.
foreach (['phone', 'agent', 'other'] as $name) {
    $f->check(!array_filter($f->registry->visible($f->id($name)), static fn ($op) => $op->sessionOnly()),
        'Peer tools are for registered sessions only');
}
$refused(fn () => $f->registry->dialogues($a['id']), 'forbidden');
$refused(fn () => $f->registry->dialogues($f->id('agent')), 'forbidden');
$noWriter = $call(Operation::Register, ['name' => 'reader', 'valid_until' => $until,
    'instance' => $f->id('peer.reader'), 'sharing' => true], bearer: $peerHost);
$refused(fn () => $owner(['action' => 'allow', 'first' => $one, 'second' => $noWriter['contact_point_id']]), 'not_found');
$allow = ['action' => 'allow', 'first' => $one, 'second' => $two];
$refused(fn () => $owner($allow, 'other'), 'not_found');
$refused(fn () => $owner($allow, 'outsider'), 'not_found');
$refused(fn () => $owner(['second' => $one] + $allow), 'invalid_input');
$refused(fn () => $owner(['second' => $f->id('agent.point')] + $allow), 'not_found');
$refused(fn () => $owner($allow + ['extra' => true]), 'invalid_input');
$browser = static function (?array $body, int $status, array $headers = []) use ($web, $origin, $f): array {
    $request = Request::create($origin.'/app/dialogues', $body === null ? 'GET' : 'POST',
        server: $headers + ['CONTENT_TYPE' => 'application/json', 'HTTP_ORIGIN' => $origin,
            'HTTP_X_SOHUB_VIEW' => $f->id('phone'), 'HTTP_AUTHORIZATION' => 'Bearer test-web-phone'],
        content: $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR));
    $result = $web->handle($request);
    $f->check($result->getStatusCode() === $status, 'Owner dialogue HTTP '.$result->getStatusCode().' expected '.$status);
    return $status === 200 ? json_decode($result->getContent(), true, flags: JSON_THROW_ON_ERROR) : [];
};
$browser($allow, 403, ['HTTP_ORIGIN' => 'https://other.test']);
$browser($allow, 403, ['HTTP_X_SOHUB_VIEW' => $f->id('other')]);
$f->check(!$browser(null, 200)['items'], 'Refused changes do not open a grant');
$granted = $browser($allow, 200)['items'];
$f->check(count($granted) === 1 && $granted[0]['first'] === $one && $granted[0]['second'] === $two, 'Exact pair granted');
$dialogue = $granted[0]['id'];
$f->check($owner(['first' => $two, 'second' => $one] + $allow)['items'] === $granted, 'Active grant kept');
$f->check($owner()['items'] === $granted && $owner(who: 'other')['items'] === [], 'Grants are private to their operator');
$f->check($granted[0]['first_name'] === 'alpha' && $granted[0]['second_name'] === 'beta'
    && $granted[0]['second_ended'] === false && $granted[0]['second_available_until'] === null,
    'The owner sees the original names without assuming activity');
$f->sql("INSERT INTO session_activity (contact_id, instance_id, request_id, state, client, observed_at)
    VALUES (?, ?, ?, 'idle', 'claude', clock_timestamp())", [$two,$f->id('peer.beta'),$f->id('peer.beta.activity')]);
$current = $browser(null,200)['items'][0];
$f->check($current['second_name'] === 'beta Claude' && $current['second_available_until'] !== null,
    'Fresh activity names the exact client for the owner');
$f->sql("UPDATE session_activity SET observed_at=now()-interval '16 seconds' WHERE contact_id=?",[$two]);
$stale = $owner()['items'][0];
$f->check($stale['second_name'] === 'beta Claude' && $stale['second_available_until'] === null
    && $stale['second_ended'] === false, 'Stale activity cannot claim availability or closure');
$read = ['action' => 'read', 'dialogue_id' => $dialogue];
$revoke = ['action' => 'revoke', 'dialogue_id' => $dialogue];
foreach (['other', 'outsider'] as $who) {
    $refused(fn () => $owner($read, $who), 'not_found');
    $refused(fn () => $owner($revoke, $who), 'not_found');
}
$f->check($list($a)['items'] === [['id' => $dialogue, 'peer_id' => $two, 'name' => 'beta']], 'Peer named');

$message = $send($a, $dialogue, "Synthetic question\n\tindented", 'peer.question');
$f->check($notices($b) === ['items'=>[['id'=>$dialogue,'peer_id'=>$one,'name'=>'alpha','notice_id'=>$message]],
    'messages'=>[]], 'Only a peer identifier and the newest message identifier, no body');
$f->check($notices($a) === $list($a) && !$notices($c)['items'], 'No echo or third-party notification');
$refused(fn () => $f->registry->call($b['id'], Operation::Peers,
    (object)['dialogue_id'=>$dialogue, 'notices'=>true]), 'invalid_input');
$f->check($send($a, $dialogue, "Synthetic question\n\tindented", 'peer.question') === $message, 'Exact retry');
$refused(fn () => $send($a, $dialogue, 'Changed', 'peer.question'), 'request_conflict');
$refused(fn () => $send($a, $dialogue, 'Late', 'peer.late', expires: gmdate('Y-m-d\TH:i:s\Z', time() - 10)), 'expired');
$refused(fn () => $send($a, $dialogue, '   ', 'peer.blank'), 'invalid_input');
$refused(fn () => $send($a, $dialogue, 'Orphan', 'peer.orphan', $f->id('unknown')), 'not_found');

// Through the real MCP door with the session credential.
$mcp = new Transport($f->registry, $identity, new McpSessions(new Database($db)), []);
$tool = function (string $secret, Operation $op, array $arguments) use ($mcp, $f): array {
    $meta = ['io.modelcontextprotocol/protocolVersion' => '2026-07-28',
        'io.modelcontextprotocol/clientCapabilities' => (object) []];
    $response = $mcp->handle(Request::create('/mcp', 'POST', server: [
        'HTTP_AUTHORIZATION' => 'Bearer '.$secret, 'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json, text/event-stream', 'HTTP_MCP_PROTOCOL_VERSION' => '2026-07-28',
        'HTTP_MCP_METHOD' => 'tools/call', 'HTTP_MCP_NAME' => $op->tool(),
    ], content: json_encode(['jsonrpc' => '2.0', 'id' => 42, 'method' => 'tools/call',
        'params' => ['_meta' => $meta, 'name' => $op->tool(), 'arguments' => (object) $arguments]], JSON_THROW_ON_ERROR)));
    $f->check($response->getStatusCode() === 200, 'MCP status '.$response->getStatusCode());
    return json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR)['result'];
};
$answer = $tool($b['credential'], Operation::PeerSend, ['request_id' => $f->id('peer.answer'),
    'expires_at' => $f->ids['write_time'],
    'input' => ['dialogue_id' => $dialogue, 'text' => 'Synthetic answer', 'in_reply_to' => $message]]);
$f->check(!$answer['isError'], 'Peer answers');
$seen = $tool($a['credential'], Operation::Peers, ['dialogue_id' => $dialogue])['structuredContent']['result']['messages'];
$f->check(array_column($seen, 'source_id') === [$one, $two] && $seen[1]['in_reply_to'] === $message
    && !isset($seen[0]['in_reply_to']), 'Ordered private history');
$f->check($owner($read)['messages'] === $seen, 'Operator reads the same history');
$tracked = static fn ($session, $id) => $tool($session['credential'], Operation::Peers,
    ['dialogue_id'=>$id,'receipts'=>true])['structuredContent']['result']['messages'];
$refused(fn () => $f->registry->call($a['id'], Operation::Peers, (object)['receipts'=>true]), 'invalid_input');
$refused(fn () => $f->registry->call($c['id'], Operation::Peers,
    (object)['dialogue_id'=>$dialogue,'receipts'=>true]), 'not_found');
$f->check($tracked($a, $dialogue) === $seen, 'Owner, notices and old clients never claim a peer request');
$audit = $read + ['paged' => true];
$refused(fn () => $owner($audit, 'other'), 'not_found');
$refused(fn () => $owner($allow + ['paged'=>true]), 'invalid_input');
$view = $owner($audit);
$f->check(!$view['has_more'] && !isset($view['messages'][0]['requested_at'])
    && $tracked($a, $dialogue) === $seen, 'Inspection does not mark a message as received');
$firstRequest = $tracked($b, $dialogue);
$f->check(isset($firstRequest[1]['requested_at']) && !isset($firstRequest[0]['requested_at']),
    'Only the sender sees its peer request');
$f->check(isset($tracked($a, $dialogue)[0]['requested_at']) && $tracked($b, $dialogue) === $firstRequest,
    'Mutual, idempotent and explicit retrieval');
$older = $owner($audit + ['before_id'=>$seen[1]['id']]);
$f->check(count($older['messages'])===1 && $older['messages'][0]['id']===$message
    && $older['messages'][0]['requested_at']===$tracked($a,$dialogue)[0]['requested_at'],
    'An owner can follow first retrieval and page the same dialogue without marking access');
$f->check($owner($read)['messages'] === $seen && $list($a, $dialogue)['messages'] === $seen,
    'Owner and legacy views stay unchanged');
$f->check($phoneRows() === $before, 'No phone message, delivery or echo');

$f->check($list($c) === ['items' => [], 'messages' => []], 'Third session sees nothing');
$refused(fn () => $list($c, $dialogue), 'not_found');
$refused(fn () => $send($c, $dialogue, 'Intrusion', 'peer.intrusion'), 'not_found');

// No REST door, for the browser or for a session credential.
$f->check(!$identity->authenticate(Request::create('/', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$a['credential']]),
    'api'), 'Session credential stays on MCP');
$call(Operation::Peers, [], 404);
$f->api('phone', 'agents.list.v1', 404, code: 'not_found');

$f->check($browser($revoke, 200)['items'] === [], 'Revoked');
$f->check(!$notices($a)['items'] && !$notices($b)['items'], 'Revocation also stops discovery');
$f->check($owner($revoke)['items'] === [], 'Revocation repeats safely');
$f->check($list($a)['items'] === [] && $list($b)['items'] === [], 'Revoked for both');
$refused(fn () => $list($b, $dialogue), 'not_found');
foreach (['message_id', 'before_id'] as $selector) {
    $refused(fn () => $f->registry->call($b['id'], Operation::Peers,
        (object)['dialogue_id'=>$dialogue, $selector=>$message, 'receipts'=>true]), 'not_found');
}
$refused(fn () => $send($a, $dialogue, "Synthetic question\n\tindented", 'peer.question'), 'not_found');
$f->check($owner($read)['messages'] === $seen, 'Operator keeps the history');
$next = $owner($allow)['items'][0]['id'];
$f->check($next !== $dialogue && $list($b, $next)['messages'] === [], 'A new grant starts empty');
$refused(fn () => $list($a, $dialogue), 'not_found');
$refused(fn () => $send($a, $next, "Synthetic question\n\tindented", 'peer.question'), 'request_conflict');

$refused(fn () => $send($b, $next, str_repeat('x', 8193), 'peer.large'), 'invalid_input');
$burst = [];
for ($i = 0; $i < 5; ++$i) {
    $burst[] = $latest = $send($b, $next, str_repeat('🌍', 2048), 'peer.bound.'.$i);
}
$bounded = $tool($a['credential'], Operation::Peers, ['dialogue_id' => $next]);
$entries = $bounded['structuredContent']['result']['messages'];
$f->check(strlen(json_encode($bounded)) < 130000 && end($entries)['id'] === $latest,
    'The latest peer message stays readable when older messages fill the transport window');

$f->check($notices($a)['items'][0]['notice_id'] === $latest, 'Only the last entry in a burst rings');
$selected = $tracked($a, $next);
$f->check(count($selected)<5 && count($selected)===(int)$f->sql(
    'SELECT count(*) FROM agent_dialogue_message WHERE dialogue_id=? AND requested_at IS NOT NULL',[$next])->fetchColumn(),
    'Messages outside the selected suffix stay unmarked');
$send($a, $next, 'Answer', 'peer.six', $latest);
$last = $send($b, $next, 'Another', 'peer.seven');
$f->check(!isset($notices($a)['items'][0]['notice_id']), 'A rapid seventh turn cannot keep waking agents');
$f->check(in_array($last, array_column($list($a, $next)['messages'], 'id')), 'Quiet entries remain readable');
$f->sql("UPDATE agent_dialogue_message SET created_at=created_at-interval '2 days' WHERE dialogue_id=?", [$next]);
$f->check(!isset($notices($a)['items'][0]['notice_id']), 'Old messages never wake a session');
$history = fn (array $session, array $filter) => $f->registry->call($session['id'], Operation::Peers,
    (object) (['dialogue_id'=>$next, 'receipts'=>true] + $filter))->result;
$exact = ['message_id'=>$burst[0]];
foreach ([$exact, ['before_id'=>$latest], ['paged'=>true]] as $selector) {
    $refused(fn () => $f->registry->call($a['id'], Operation::Peers, (object)$selector), 'invalid_input');
    $refused(fn () => $history($c, $selector), 'not_found');
}
$refused(fn () => $history($a, $exact + ['before_id'=>$latest]), 'invalid_input');
$refused(fn () => $history($a, ['before_id'=>$message]), 'not_found');
$refused(fn () => $history($a, ['message_id'=>$message]), 'not_found');
$old = $tool($a['credential'], Operation::Peers, ['dialogue_id'=>$next, 'receipts'=>true] + $exact);
$entry = $old['structuredContent']['result']['messages'];
$f->check(count($entry)===1 && $entry[0]['id']===$burst[0] && $entry[0]['text_bytes']===8192
    && $entry[0]['text']===str_repeat('🌍', 2048) && !isset($entry[0]['requested_at']),
    'An exact old entry survives the byte boundary and sleep intact');
$proof = $history($b, $exact)['messages'][0]['requested_at'];
$f->check($proof && $history($a, $exact)['messages']===$entry && $history($b, $exact)['messages'][0]['requested_at']===$proof
    && !isset($history($b, ['message_id'=>$burst[1]])['messages'][0]['requested_at']),
    'Retry keeps one receipt and does not mark the next unseen entry');
$newest = $history($a, ['paged'=>true]);
$f->check($newest['has_more'] && $newest['messages'][0]['id']===$latest,
    'Byte-bound pages report older history');
$fresh = $send($b, $next, 'Fresh', 'peer.fresh.notice');
$f->check($notices($a)['items'][0]['notice_id'] === $fresh, 'A new exchange after quiet time can ring');
$collected = array_column($newest['messages'], 'id');
while ($newest['has_more']) {
    $newest = $history($a, ['before_id'=>$collected[0]]);
    $f->check($newest['messages'] && count($collected)<7, 'Every continuation advances');
    $collected = [...array_column($newest['messages'], 'id'), ...$collected];
}
$f->check(array_slice($collected,0,5)===$burst && count($collected)===7 && end($collected)===$last
    && !isset($history($b,['message_id'=>$fresh])['messages'][0]['requested_at']),
    'Concurrent arrival cannot move a page boundary or earn a receipt');
$f->sql(<<<'SQL'
    INSERT INTO agent_dialogue_message (id,dialogue_id,source_id,request_id,text,expires_at,created_at)
    SELECT gen_random_uuid(), ?, ?, gen_random_uuid(), 'Same clock', now()+interval '1 minute', statement_timestamp()
    FROM generate_series(1,105)
    SQL, [$next, $two]);
$firstPage = $history($a, ['paged'=>true]);
$older = $history($a, ['before_id'=>$firstPage['messages'][0]['id']]);
$sameClock = array_merge(array_slice($older['messages'],-5), $firstPage['messages']);
$expected = $f->sql("SELECT id FROM agent_dialogue_message WHERE dialogue_id=? AND text='Same clock' ORDER BY id",
    [$next])->fetchAll(PDO::FETCH_COLUMN);
$f->check(count($firstPage['messages'])===100 && $firstPage['has_more'] && array_column($sameClock,'id')===$expected,
    'The row boundary uses a stable tie breaker even when every timestamp is identical');

// Suspended then closed endpoints.
$expiry = $f->sql('SELECT expires_at FROM access_context WHERE id = ?', [$b['id']])->fetchColumn();
$f->sql("UPDATE access_context SET expires_at = now() - interval '1 minute' WHERE id = ?", [$b['id']]);
$f->check($list($a)['items'] === [], 'Expired peer hidden');
$refused(fn () => $history($a, $exact), 'not_found');
$refused(fn () => $send($a, $next, 'Too late', 'peer.expired'), 'not_found');
$refused(fn () => $list($b), 'forbidden');
$f->sql('UPDATE access_context SET expires_at = ? WHERE id = ?', [$expiry, $b['id']]);
$call(Operation::End, ['instance' => $f->id('peer.beta'), 'contact_point_id' => $two], bearer: $peerHost);
$f->check($list($a)['items'] === [], 'Closed peer hidden');
$refused(fn () => $send($a, $next, 'Gone', 'peer.gone'), 'not_found');
$refused(fn () => $owner($allow), 'not_found');
$replacement = $call(Operation::Register, ['name' => 'beta', 'valid_until' => $until, 'sharing' => true,
    'outbound' => true, 'thread_key' => hash('sha256', 'beta'), 'instance' => $f->id('peer.fresh')], bearer: $peerHost);
$historic = $owner()['items'][0];
$f->check($historic['second_head'] === $replacement['contact_point_id'] && $historic['second'] === $two,
    'Only the owner can follow the old grant to the newer conversation');
$f->check($historic['second_name'] === 'beta Claude' && $historic['second_ended'] === true
    && $historic['second_available_until'] === null, 'Original name and closure survive a replacement');
$refused(fn () => $list($replacement, $next), 'not_found');
$refused(fn () => $history($replacement, $exact), 'not_found');
$f->sql('DELETE FROM allowed_contact WHERE context_id=? AND contact_id=?',[$f->id('phone'),$two]);
$hidden = $owner()['items'][0];
$f->check($hidden['id'] === $next && $hidden['second_head'] === null && $hidden['second_name'] === null
    && $hidden['second_ended'] === null && $hidden['second_available_until'] === null,
    'Losing access withholds the name and lifecycle without hiding the revocation control');
$f->check($owner(['action' => 'revoke', 'dialogue_id' => $next])['items'] === [], 'Closed pair still revocable');
$refused(fn () => $history($a, $exact), 'not_found');
$refused(fn () => $history($a, ['before_id'=>$latest]), 'not_found');
$fresh = $owner(['action' => 'allow', 'first' => $one, 'second' => $replacement['contact_point_id']])['items'][0]['id'];
$f->check($fresh !== $next && $list($replacement, $fresh)['messages'] === [], 'Replacement receives a fresh dialogue');
$refused(fn () => $list($replacement, $next), 'not_found');
$f->check($owner(['action' => 'allow', 'first' => $one, 'second' => $three])['items'] !== [], 'Another exact pair');

// Erasing the operator's account removes grants and text.
$f->sql("INSERT INTO account VALUES (?, 'peers@example.org', 'Synthetic', 'fixture')", [$f->id('person')]);
$f->sql('DELETE FROM account WHERE actor_id = ?', [$f->id('person')]);
$f->check(!$f->sql('SELECT (SELECT count(*) FROM agent_dialogue) + (SELECT count(*) FROM agent_dialogue_message)')
    ->fetchColumn(), 'Erased with the account');
