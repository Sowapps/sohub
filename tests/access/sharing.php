<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Protocol\Operation;

$grant('phone', Operation::Preferences);
$grant('phone', Operation::Configure);
$grant('other', Operation::Preferences);
$runId = $f->id('sync.run');
$shared = $call(Operation::Register, ['sharing' => true, 'instance' => $runId] + $registration, bearer: $key);
$peer = ['contact_point_id' => $shared['contact_point_id']];
$binding = $peer + ['instance' => $runId];
$call(Operation::Preferences, ['contact_point_id' => $active['contact_point_id']], 404);
$call(Operation::Preferences, $peer, 403, 'other');
$call(Operation::Observe, $binding, 404, bearer:$otherHost['credential']);
$call(Operation::Observe, ['instance' => $f->id('wrong.run')] + $binding, 404, bearer:$key);
$f->check($call(Operation::Observe, $binding, bearer:$key)['mode'] === 'explicit', 'Sharing starts disabled');
$snapshot = $binding + ['events' => [['id' => $f->id('visible.final'), 'category' => 'final', 'text' => 'Local result']],
    'incomplete' => false, 'snapshot' => true];
$call(Operation::Publish, $snapshot, 403, bearer:$key, revision:1);
$settings = $peer + ['mode' => 'demand', 'detail' => 'final'];
$call(Operation::Configure, $settings, revision:1);
$call(Operation::Configure, $settings, 409, revision:1);
$call(Operation::Publish, $snapshot, 409, bearer:$key, revision:1);
$call(Operation::Publish, ['snapshot' => false] + $snapshot, 403, bearer:$key, revision:2);
$local = ['events' => [['id' => $f->id('visible.local'), 'category' => 'local', 'text' => 'Local question']]] + $snapshot;
$call(Operation::Publish, $local, 403, bearer:$key, revision:2);
$call(Operation::Publish, $snapshot, bearer:$key, request:$f->id('retry.sync'), revision:2);
$call(Operation::Publish, $snapshot, bearer:$key, request:$f->id('retry.sync'), revision:2);
$call(Operation::Publish, $snapshot, 403, bearer:$key, revision:2);
$f->check(isset($call(Operation::Preferences, $peer)['checked_at']), 'Fresh source observation returned');
$push->change($ctx, 'enable', $endpoint);
$f->check(!$push->tick($send), 'Snapshot is silent');
$call(Operation::Configure, ['mode'=>'continuous', 'detail'=>'dialogue'] + $peer, revision:2);
$call(Operation::Publish, $snapshot, bearer:$key, revision:3);
$call(Operation::Publish, ['snapshot'=>false] + $local, bearer:$key, revision:3);
$bad = $local;
$bad['events'][0]['text'] = 'Different';
$call(Operation::Publish, $bad, 409, bearer:$key, revision:3);
$f->check(!$push->tick($send), 'Local input is silent');
$pending = $call(Operation::Inbox, $peer)['items'];
$f->check(count($pending) === 2, 'Snapshot deduplicated and local input queued once');
foreach ($pending as $item) {
    $call(Operation::Receive, ['delivery_id'=>$item['id']], revision:$item['revision']);
}
$items = $call(Operation::History, $peer)['items'];
$f->check(array_column($items, 'observed_as') === ['local', 'final'], 'History retains local authorship');
$f->check(!$call(Operation::Poll, [], bearer:$key)['items'], 'No observed message routed back to the terminal');
$f->check(!$f->sql("SELECT 1 FROM management_receipt WHERE intent::text LIKE '%Local result%'")->fetchColumn(),
    'No text in the management ledger');
$call(Operation::Configure, ['mode'=>'explicit'] + $settings, revision:3);
$call(Operation::Publish, $snapshot, 409, bearer:$key, revision:3);
$call(Operation::Publish, $snapshot, 403, bearer:$key, revision:4);
$call(Operation::End, $binding, bearer:$key);
$call(Operation::Observe, $binding, 404, bearer:$key);
