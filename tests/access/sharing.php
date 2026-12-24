<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Protocol\Operation;

$grant('phone', Operation::Preferences);
$grant('phone', Operation::Configure);
$grant('other', Operation::Preferences);
$runId = $f->id('sync.run');
$threadHash = hash('sha256','shared thread');
$shared = $call(Operation::Register, ['thread_key'=>$threadHash, 'sharing' => true, 'instance' => $runId] + $registration, bearer: $key);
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
$f->check($call(Operation::Preferences,$peer)['catch_up'] === 5, 'New contact proposes five');
foreach ([0,11,'5',1.5] as $limit) {
    $call(Operation::Configure, $peer + ['mode'=>'demand','detail'=>'dialogue','catch_up'=>$limit], 400, revision:1);
}
$settings = $peer + ['mode' => 'demand', 'detail' => 'final'];
$legacy = $call(Operation::Configure, $settings, revision:1);
$f->check($legacy['catch_up'] === 1, 'An older browser enables only one item');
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
$summary = fn ($id) => array_column($call(Operation::Contacts, ['sessions'=>'retained'])['items'], null, 'id')[$id];
$awaiting = $summary($shared['contact_point_id']);
$f->check($awaiting['unread'] === 0 && !isset($awaiting['preview']['text']),
    'Silent updates have no badge and pending bodies stay private');
$pending = $call(Operation::Inbox, $peer)['items'];
$f->check(count($pending) === 2, 'Snapshot deduplicated and local input queued once');
foreach ($pending as $item) {
    $call(Operation::Receive, ['delivery_id'=>$item['id']], revision:$item['revision']);
}
$latest = $summary($shared['contact_point_id']);
$f->check($latest['preview']['direction'] === 'outgoing' && $latest['preview']['text'] === 'Local question',
    'Delivered local prompts keep the direction shown in the thread');
$items = $call(Operation::History, $peer)['items'];
$f->check(array_column($items, 'observed_as') === ['local', 'final'], 'History retains local authorship');
$f->check(!$call(Operation::Poll, [], bearer:$key)['items'], 'No observed message routed back to the terminal');
$f->check(!$f->sql("SELECT 1 FROM management_receipt WHERE intent::text LIKE '%Local result%'")->fetchColumn(),
    'No text in the management ledger');
$call(Operation::Configure, ['mode'=>'explicit'] + $settings, revision:3);
$call(Operation::Publish, $snapshot, 409, bearer:$key, revision:3);
$call(Operation::Publish, $snapshot, 403, bearer:$key, revision:4);
$batch = [];
foreach (range(1,6) as $i) {
    $batch[] = ['id'=>$f->id('sync.item.'.$i),'category'=>'final','text'=>'Recent '.$i];
}
$five = ['events'=>array_slice($batch,0,5)] + $snapshot;
$more = ['events'=>$batch] + $snapshot;
$window = ['catch_up'=>5] + $settings;
$call(Operation::Configure, $window, revision:4);
$call(Operation::Publish, $more, 403, bearer:$key, revision:5);
$lastOnly = ['events'=>[$batch[4]]] + $snapshot;
$call(Operation::Publish, $lastOnly, bearer:$key, revision:5);
$call(Operation::Publish, $five, 403, bearer:$key, revision:5);
$call(Operation::Configure, ['mode'=>'continuous'] + $window, revision:5);
$call(Operation::Publish, ['snapshot'=>false] + $five, 403, bearer:$key, revision:6);
$call(Operation::Publish, $five, bearer:$key, revision:6);
$call(Operation::Publish, $five, bearer:$key, revision:6);
$inbox = $call(Operation::Inbox,$peer)['items'];
$f->check(count($inbox)===5 && !$push->tick($send), 'Five silent messages, no duplicates or alerts');
foreach ($inbox as $item) {
    $call(Operation::Receive, ['delivery_id'=>$item['id']], revision:$item['revision']);
}
$f->check($summary($shared['contact_point_id'])['preview']['text']==='Recent 5','Older inserts preserve the preview');
$firstPage = $call(Operation::History,['limit'=>2]+$peer);
$nextPage = $call(Operation::History,['limit'=>2,'cursor'=>$firstPage['next_cursor']]+$peer);
$f->check($nextPage['items'][0]['content']['text']==='Recent 3','Stable positions across pages');
$texts = array_map(fn($item)=>$item['content']['text'], $call(Operation::History,$peer)['items']);
$f->check(array_slice($texts,0,5)===['Recent 5','Recent 4','Recent 3','Recent 2','Recent 1'], 'Snapshot order');
$call(Operation::Configure, ['catch_up'=>2] + $settings, revision:6);
$call(Operation::Publish, $five, 409, bearer:$key, revision:6);
$call(Operation::Publish, $five, 403, bearer:$key, revision:7);
$f->check(count($call(Operation::History,$peer)['items'])===7, 'Narrowing retains history');
$call(Operation::End, $binding, bearer:$key);
$call(Operation::Observe, $binding, 404, bearer:$key);

if (in_array('--sharing',$argv,true)) {
    $id = $f->id('sync.renewed');
    $fresh = $call(Operation::Register, ['sharing'=>true,'thread_key'=>$threadHash,'instance'=>$id]+$registration,bearer:$key);
    $renewed = ['contact_point_id'=>$fresh['contact_point_id']];
    $call(Operation::Configure,$renewed + $window,revision:1);
    $call(Operation::Publish,$renewed + ['instance'=>$id] + $five,bearer:$key,revision:2);
    $f->check(!$call(Operation::Inbox,$renewed)['items'], 'No replay after renewal of same thread');
    $journey=$call(Operation::History,$renewed + ['sessions'=>'continuous']);
    $f->check(count($journey['items'])===7,'Previously received observations remain visible once');
    $call(Operation::End,$renewed + ['instance'=>$id],bearer:$key);
}
$enabled = $call(Operation::Register, ['sharing'=>true, 'outbound'=>true,
    'instance'=>$f->id('outbound.run')] + $registration, bearer:$key);
$f->check($enabled['recipient_id'] === $f->id('phone.point'), 'Only the approving device is returned');
$direct['request_id'] = $f->id('initiate');
$posted = $tool($enabled['credential'], Operation::Send, $direct);
$f->check(!$posted['isError'] && $tool($enabled['credential'], Operation::Send, $direct) === $posted,
    'Explicit initiation without transcript access, one message on retry');
$direct['input']['target']['id'] = $f->id('other.point');
$direct['request_id'] = $f->id('wrong.device');
$f->check($tool($enabled['credential'], Operation::Send, $direct)['isError'], 'No unrelated device');
$unopened = $summary($enabled['contact_point_id']);
$f->check($unopened['unread'] === 1 && $unopened['preview']['direction'] === 'incoming'
    && !isset($unopened['preview']['text']), 'Badge is scoped to the phone without a premature disclosure');
$in = $call(Operation::Inbox, ['contact_point_id'=>$enabled['contact_point_id']])['items'];
$f->check(count($in) === 1 && $in[0]['text'] === 'Unsolicited', 'Exactly one message in browser inbox');

if (in_array('--sharing', $argv, true)) {
    // Reproduce the previous layout in this disposable schema with real policies in place.
    $db->beginTransaction();
    try {
        $db->exec('ALTER TABLE session_sharing DROP COLUMN catch_up');
        $db->exec('ALTER TABLE message DROP COLUMN history_at');
        $f->sql("UPDATE session_sharing SET mode='demand' WHERE contact_id=?", [$peer['contact_point_id']]);
        $db->exec(file_get_contents(__DIR__.'/../../database/032_recent_messages.sql'));
        $depth = fn ($point) => $f->sql('SELECT catch_up FROM session_sharing WHERE contact_id=?',
            [$point['contact_point_id']])->fetchColumn();
        $f->check($depth($peer) === 1 && $depth($enabled) === 5, 'Upgrade preserves consent on enabled contacts');
    } finally {
        $db->rollBack();
    }
}

if (in_array('--sharing',$argv,true)) {
    // Two hosts serving one phone. Reverse the replies and reject both crossovers.
    $agents = [];
    foreach (['left'=>$key, 'right'=>$otherHost['credential']] as $name=>$hostKey) {
        $instance=$f->id('parallel.'.$name);
        $point=$call(Operation::Register, ['instance'=>$instance,'thread_key'=>hash('sha256',$name),
            'sharing'=>true]+$registration, bearer:$hostKey);
        $sent=$call(Operation::Send, ['target'=>['kind'=>'contact_point','id'=>$point['contact_point_id']],
            'content'=>$text('For '.$name)],202);
        $agents[]=[$point,$sent,$instance,$hostKey,$name];
    }
    foreach ($agents as [$point,$sent,$instance,$hostKey]) {
        $items=$call(Operation::Poll, [], bearer:$hostKey)['items'];
        $f->check(array_column($items,'contact_point_id')===[$point['contact_point_id']], 'Isolated host polling');
        $simulate($sent,$instance,$hostKey);
    }
    foreach ([1,0] as $i) {
        [$point,$sent,$instance,$hostKey,$name]=$agents[$i];
        $response=['request_id'=>$f->id('reply.'.$name),'expires_at'=>$f->ids['write_time'],
            'input'=>['content'=>$text('From '.$name),'in_reply_to'=>$sent['id']]];
        $f->check($tool($agents[1-$i][0]['credential'],Operation::Send,$response)['isError'], 'Crossed reply denied');
        $response['request_id']=$f->id('valid.reply.'.$name);
        $answer=$tool($point['credential'],Operation::Send,$response)['structuredContent']['result'];
        $target=['contact_point_id'=>$point['contact_point_id']];
        $items=$call(Operation::Inbox,$target)['items'];
        $f->check(count($items)===1 && $items[0]['message_id']===$answer['id']
            && $items[0]['text']==='From '.$name && $answer['in_reply_to']===$sent['id'], 'Correct independent reply');
    }
    foreach ($agents as [$point,,$instance,$hostKey]) {
        $call(Operation::End,['contact_point_id'=>$point['contact_point_id'],'instance'=>$instance],bearer:$hostKey);
    }
    echo "Two simultaneous host bindings and crossed reply refusal passed.\n";
}
