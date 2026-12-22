<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Infrastructure\Database;
use Sowapps\SoHub\Infrastructure\McpSessions;
use Sowapps\SoHub\Protocol\Operation;

$issue = Operation::IssueToken;
$withdraw = Operation::WithdrawToken;
$tokens = Operation::Tokens;
$spec = ['name' => 'Inventory', 'audience' => 'api', 'operation' => Operation::Devices->value,
    'targets' => [$f->id('shared')], 'valid_until' => $until];
$call($issue, $spec, 403);
foreach ([$issue, $withdraw, $tokens] as $op) {
    $grant('phone', $op);
    $grant('other', $op);
}
$call($issue, ['targets' => []] + $spec, 400);
$call($issue, ['targets' => [$f->id('shared'), $f->id('shared')]] + $spec, 400);
$call($issue, ['targets' => [$f->id('remote')]] + $spec, 404);
$call($issue, ['targets' => [$f->id('private')]] + $spec, 404);
$call($issue, ['operation' => Operation::SetLocks->value] + $spec, 400);
$call($issue, ['valid_until' => '2000-01-01T00:00:00Z'] + $spec, 400);
$call($issue, ['audience' => 'web'] + $spec, 400);
$pat = $call($issue, $spec, request: $f->id('pat.issue'));
$copy = $call($issue, $spec, request: $f->id('pat.issue'));
$f->check($copy['id'] === $pat['id'] && !isset($copy['credential']), 'One-time personal secret');
$listing = fn () => array_column($call($tokens, [])['items'], null, 'id');
$entry = $listing()[$pat['id']];
$f->check(!isset($entry['last_used_at']) && !isset($entry['credential']) && $entry['targets'] === $spec['targets'],
    'Unused, scoped and redacted');
$program = $f->registry->view($pat['id']);
$f->check($program->represented === $f->id('person') && $program->actor !== $program->represented
    && $program->channel === 'personal' && !$program->administrator, 'Program acting for a person');
$inventory = fn () => $call(Operation::Devices, [], bearer: $pat['credential']);
$expected = $inventory();
$f->check(array_column($expected['items'], 'id') === $spec['targets'] && isset($listing()[$pat['id']]['last_used_at']),
    'First use and fixed device scope');
$call(Operation::Contacts, [], 403, bearer: $pat['credential']);
$call($issue, $spec, 404, bearer: $pat['credential']);
$tool($pat['credential'], Operation::Devices, [], 401);
$call($withdraw, ['token_id' => $host['id']], 404);
$call($withdraw, ['token_id' => $pat['id']], 404, 'other');
$f->check(!$call($tokens, [], actor: 'other')['items'], 'Holder only');
$f->sql("INSERT INTO device (id, organization_id, name) VALUES (?, ?, 'Later')", [$f->id('later'), $f->id('home')]);
foreach ([$pat['id'], $f->id('phone')] as $context) {
    $f->sql('INSERT INTO allowed_device VALUES (?, ?, ?)', [$f->id('home'), $context, $f->id('later')]);
}
$f->sql("INSERT INTO allowed_operation VALUES (?, 'contacts.list', 1)", [$pat['id']]);
$f->check($inventory() === $expected, 'Adding targets to both grants cannot expand token scope');
$call(Operation::Contacts, [], 403, bearer: $pat['credential']);
$f->sql('DELETE FROM allowed_device WHERE device_id = ?', [$f->id('later')]);
$f->sql('DELETE FROM allowed_device WHERE context_id = ? AND device_id = ?', [$f->id('phone'), $f->id('shared')]);
$f->check($inventory()['items'] === [], 'Lost issuer target excluded');
$f->sql('INSERT INTO allowed_device VALUES (?, ?, ?)', [$f->id('home'), $f->id('phone'), $f->id('shared')]);
$f->sql("DELETE FROM allowed_operation WHERE context_id = ? AND operation = 'devices.list'", [$f->id('phone')]);
$call(Operation::Devices, [], 403, bearer: $pat['credential']);
$grant('phone', Operation::Devices);
$remote = $call($issue, ['audience' => 'mcp'] + $spec);
$call(Operation::Devices, [], 401, bearer: $remote['credential']);
$f->check($tool($remote['credential'], Operation::Devices, [])['structuredContent']['result'] === $expected, 'API and MCP parity');
$contact = $call($issue, ['operation' => Operation::Contacts->value, 'targets' => [$active['contact_point_id']]] + $spec);
$f->check(array_column($call(Operation::Contacts, [], bearer: $contact['credential'])['items'], 'id')
    === [$active['contact_point_id']], 'Fixed contact scope');
$f->sql("UPDATE access_context SET expires_at = now() - interval '1 minute' WHERE id = ?", [$contact['id']]);
$call(Operation::Contacts, [], 401, bearer: $contact['credential']);
$legacy = new McpSessions(new Database($db));
$handle = $legacy->open($remote['id']);
$legacy->resume($remote['id'], $handle, true);
foreach ([$pat, $remote, $contact] as $token) {
    $call($withdraw, ['token_id' => $token['id']]);
}
$f->check(!$listing() && !$legacy->resume($remote['id'], $handle, false), 'Withdraw session and token');
$tool($remote['credential'], Operation::Devices, [], 401);
$call(Operation::Devices, [], 401, bearer: $pat['credential']);
