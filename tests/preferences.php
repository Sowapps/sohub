<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

$base = 'preferences';
$contact = $base.'?contact_point_id='.$f->id('agent.point');
$change = static fn (string $mode, int $revision = 0) => ['mode' => $mode, 'expected_revision' => $revision];
$read = static function (string $path) use ($browser, $f): array {
    $reply = $browser($path);
    $f->check($reply->isSuccessful() && $reply->headers->hasCacheControlDirective('no-store'), 'Private preference');
    return json_decode($reply->getContent(), true, flags: JSON_THROW_ON_ERROR);
};
$f->check($read($base) === ['mode' => 'queue', 'revision' => 0]
    && $browser($contact)->getStatusCode() === 403, 'Queue without steering on ordinary contacts');
$f->check($browser($base, 'unknown')->getStatusCode() === 401, 'No anonymous preferences');
foreach (['other', 'agent', 'limited', 'host'] as $name) {
    $f->check($browser($base, $name)->getStatusCode() === 403, 'Only personal browser contexts with messaging');
}
foreach ([$f->id('other.point'), $f->id('outsider.point')] as $hidden) {
    $path = $base.'?contact_point_id='.$hidden;
    $f->check($browser($path)->getStatusCode() === 404
        && $browser($path, body: $change('queue'))->getStatusCode() === 404, 'Unlisted contact is inaccessible');
}
foreach (['?actor_id='.$f->id('person'), '?contact_point_id=', '?contact_point_id[]=a',
    '?contact_point_id='.$f->id('agent.point').'&contact_point_id='.$f->id('agent.point')] as $bad) {
    $f->check($browser($base.$bad, body: $change('queue'))->getStatusCode() === 400, 'Unambiguous resource');
}
foreach ([$change('inherit'), $change('steer', -1), $change('invalid'), ['mode' => 'queue'],
    ['expected_revision' => '0', 'mode' => 'queue'], $change('queue') + ['contact_point_id' => $f->id('agent.point')]] as $bad) {
    $f->check($browser($base, body: $bad)->getStatusCode() === 400, 'Strict preference shape');
}
foreach (['HTTP_ORIGIN' => 'https://other.test', 'HTTP_X_SOHUB_VIEW' => $f->id('other')] as $header => $wrong) {
    $f->check($browser($base, headers: [$header => $wrong], body: $change('steer'))->getStatusCode() === 403,
        'Cannot write from another origin or view');
}
$f->check($browser($contact, body: $change('steer'))->getStatusCode() === 403, 'Cannot enable unavailable steering');
$f->check($browser($base, body: $change('queue', 3))->getStatusCode() === 409, 'No insertion at a stale revision');
foreach ([0, 1] as $revision) {
    $writes = [$change('steer', $revision), $change('queue', $revision)];
    $outcomes = compete($f, $schema, $writes, 'preferences');
    $codes = array_column($outcomes, 0);
    $winner = $writes[array_search(200, $codes, true)]['mode'];
    sort($codes);
    $f->check($codes === [200, 409] && $read($base) === ['mode' => $winner, 'revision' => $revision + 1],
        'Exactly one writer wins creation and each update');
}
// A second person with an independent grant on the same target inherits
// their own default. Persisting a mode does not authorize an actual message.
$f->sql("UPDATE access_context SET channel='phone' WHERE id=?", [$f->id('other')]);
$f->sql("UPDATE contact_point SET capabilities=capabilities || '[\"turn.steer.v1\"]'::jsonb WHERE id=?",
    [$f->id('agent.point')]);
$f->check($browser($base, 'other')->getContent() === '{"mode":"queue","revision":0}'
    && $browser($contact, 'other')->getStatusCode() === 403, 'Private actor scope');
$f->check($browser($contact, body: $change('steer'))->getStatusCode() === 403,
    'Declared capability alone cannot authorize a timing preference');
$contacts = 'contacts.list.v1';
$capabilities = static fn ($page) => array_column($page['result']['items'], 'capabilities', 'id')[$f->id('agent.point')];
$f->check(in_array('turn.steer.v1', $capabilities($f->api('phone', $contacts, 200)), true),
    'Public API still describes the declared capability');
foreach (['', '?sessions=continuous'] as $suffix) {
    $items = $capabilities(json_decode($browser('v1/'.$contacts.$suffix)->getContent(), true));
    $f->check(!in_array('turn.steer.v1', $items, true) && in_array('text.receive.v1', $items, true),
        'Web contacts keep regular delivery without offering unauthorized guidance');
}
$ordinary = $f->write('ordinary.preference');
$ordinary['input']['content']['timing'] = 'steer';
$f->check($browser('v1/messages.send.v1', body:$ordinary)->getStatusCode() === 409, 'No guidance with only a message grant');
unset($ordinary['input']['content']['timing']);
$f->check($browser('v1/messages.send.v1', body:$ordinary)->getStatusCode() === 202, 'Normal delivery still works');
$f->sql("UPDATE contact_point SET capabilities=capabilities - 'turn.steer.v1' WHERE id=?", [$f->id('agent.point')]);
$f->sql("UPDATE access_context SET channel='mcp' WHERE id=?", [$f->id('other')]);
echo "Timing preferences and concurrent writers passed.\n";
