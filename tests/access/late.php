<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Infrastructure\{Database, WebInbox};
use Sowapps\SoHub\Infrastructure\Queue\ScheduledWorker;
use Sowapps\SoHub\Protocol\Operation;

$store = new Database($db);
$worker = new ScheduledWorker($store);
$late = function (string $name) use ($tool, $active, $reply, $f) {
    $request = ['request_id' => $f->id($name)] + $reply;
    $result = $tool($active['credential'], Operation::Send, $request)['structuredContent']['result'];
    $f->sql("UPDATE message SET created_at=now()-interval '6 hours', expires_at=now()-interval '5 hours'
        WHERE id=?", [$result['id']]);
    return $result;
};
$limited = $late('sender-limit');
$f->sql('UPDATE message SET message_expires_at=expires_at WHERE id=?',[$limited['id']]);
$f->check(!$call(Operation::Inbox,$filter)['items'], 'No recovery after sender expiry');
$stale = $late('missed');
$summary = fn () => array_column($call(Operation::Contacts, ['sessions'=>'retained'])['items'], null, 'id')
    [$active['contact_point_id']];
$f->check($summary()['unread'] === 1, 'Unopened late reply counts before maintenance');
$before = $call(Operation::Inbox, $filter)['items'];
$f->check(count($before) === 1 && $before[0]['message_id'] === $stale['id'], 'Recover before queue maintenance');
$worker->reconcile();
$state = $f->sql('SELECT state FROM delivery WHERE message_id=?', [$stale['id']])->fetchColumn();
$f->check($state === 'expired', 'Test phone slept through the alert window');
$f->check(!$f->sql('SELECT 1 FROM delivery_work WHERE delivery_id=?', [$before[0]['id']])->fetchColumn(),
    'No expired work requeued');
$alerts = $store->transaction(fn () => (new WebInbox($store))->pending(
    (new Sowapps\SoHub\Infrastructure\CurrentAccess($store))->current($ctx), alertsOnly:true));
$f->check(!$alerts['items'], 'No second notification');
$f->check($summary()['unread'] === 1, 'Directory browsing and maintenance do not acknowledge a reply');
$item = $call(Operation::Inbox, $filter)['items'][0];
$f->check($item['message_id'] === $stale['id'] && $item['text'] === 'Synthetic reply', 'Same text after expiry');
$accept = ['delivery_id'=>$item['id']];
$call(Operation::Receive, $accept, 404, revision:$before[0]['revision']);
$call(Operation::Receive, $accept, revision:$item['revision']);
$call(Operation::Receive, $accept, 404, revision:$item['revision']);
$f->check(!$call(Operation::Inbox, $filter)['items'], 'Recovered once');
$f->check($summary()['unread'] === 0, 'Actual browser acknowledgement clears the badge');
$record = $call(Operation::Message, ['message_id'=>$stale['id']]);
$f->check($record['content']['text'] === $item['text'] && $record['deliveries'][0]['state'] === 'received',
    'Reopening resolves the actual text');
$rows = array_column($call(Operation::History, $filter)['items'], null, 'id');
$f->check($rows[$stale['id']]['recovered'] && !isset($rows[$answer['id']]['recovered']),
    'Only delayed receipts are marked as recovered');
$command = $call(Operation::Send, ['target'=>['kind'=>'contact_point','id'=>$active['contact_point_id']],
    'content'=>$text('Do not repeat')], 202);
$f->sql("UPDATE message SET expires_at=now()-interval '2 hours' WHERE id=?", [$command['id']]);
$worker->reconcile();
$f->check(!$call(Operation::Poll, [], bearer:$key)['items'], 'No execution after expiry');
$delayed = $late('other-conversation');
$all = ['scope'=>'all'];
$call(Operation::Inbox, [], 400);
$call(Operation::Inbox, $all + $filter, 400);
$batch = $call(Operation::Inbox, $all);
$f->check(!$batch['unopened'] && $batch['items'][0]['message_id']===$delayed['id'], 'Authorized inbox across peers');
$event = $batch['items'][0];
$defer = ['delivery_id'=>$event['id'], 'presentation'=>'deferred'];
$open = ['delivery_id'=>$event['id'], 'presentation'=>'opened'];
$call(Operation::Receive, $open, 404, revision:$event['revision']);
$call(Operation::Receive, $defer, revision:$event['revision']);
$batch = $call(Operation::Inbox, $all);
$f->check(!$batch['items'] && $batch['unopened'] && $summary()['unread']===1, 'Receipt without opening');
$entry = array_column($call(Operation::History, $filter)['items'], null, 'id')[$delayed['id']];
$f->check($entry['unopened'] && $entry['content']['text']===$event['text'], 'Received text available on return');
$revision = $entry['deliveries'][0]['revision'];
$call(Operation::Receive, $open, 404, revision:$revision-1);
$f->sql("DELETE FROM allowed_contact WHERE context_id=? AND contact_id=?",[$ctx,$active['contact_point_id']]);
$call(Operation::Receive,$open,404,revision:$revision);
$f->check(!$call(Operation::Inbox,$all)['unopened'], 'A withdrawn peer leaves no cross-chat indicator');
$f->sql("INSERT INTO allowed_contact (organization_id, context_id, contact_id) SELECT organization_id,id,? FROM access_context WHERE id=?",
    [$active['contact_point_id'],$ctx]);
$call(Operation::Receive, $open, revision:$revision);
$call(Operation::Receive, $open, 404, revision:$revision);
$after = array_column($call(Operation::History, $filter)['items'], null, 'id')[$delayed['id']];
$f->check(!isset($after['unopened']) && $after['received_at']===$entry['received_at']
    && $summary()['unread']===0 && !$call(Operation::Inbox,$all)['unopened'], 'Opening preserves the receipt');
// Opening the conversation at its last message also opens those outside the loaded page, and nothing after it.
$older = [];
foreach (['older-one', 'older-two', 'shown', 'after'] as $name) {
    $sent = $late($name);
    $item = $call(Operation::Inbox, $all)['items'][0];
    $call(Operation::Receive, ['delivery_id'=>$item['id'], 'presentation'=>'deferred'], revision:$item['revision']);
    $older[$name] = $sent['id'];
}
$f->check($summary()['unread'] === 4, 'Four messages received without opening');
try {
    $f->registry->opened($f->id('other'), $active['contact_point_id'], $older['shown']);
    throw new LogicException('Another view cannot open messages');
} catch (Sowapps\SoHub\Protocol\Fault $refusal) {
    $f->check($refusal->status === 403, 'Another view is refused');
}
$f->registry->opened($ctx, $f->id('phone'), $older['shown']);
$f->registry->opened($ctx, $active['contact_point_id'], (string) Symfony\Component\Uid\Uuid::v7());
$f->check($summary()['unread'] === 4, 'Another person, another conversation and an unknown message open nothing');
$f->registry->opened($ctx, $active['contact_point_id'], $older['shown']);
$f->check($summary()['unread'] === 1, 'Everything up to the message shown is read, a later one stays new');
$f->registry->opened($ctx, $active['contact_point_id'], $older['after']);
$f->check($summary()['unread'] === 0 && !$call(Operation::Inbox, $all)['unopened'], 'Nothing stays unread for ever');
foreach (range(1,5) as $i) $late('burst-'.$i);
$burst=$call(Operation::Inbox,$all);
$f->check($burst['receipt_limit']===5 && count($burst['items'])===5, 'Advertise bounded group receipts');
$head=$burst['items'][0];
$group=['delivery_id'=>$head['id'],'presentation'=>'deferred','following'=>array_map(
    fn($row)=>['delivery_id'=>$row['id'],'expected_revision'=>$row['revision']], array_slice($burst['items'],1))];
$bad=$group;
$bad['following'][3]['expected_revision']++;
$call(Operation::Receive,$bad,404,revision:$head['revision']);
$f->check(count($call(Operation::Inbox,$all)['items'])===5, 'A stale last member leaves the other four untouched');
$call(Operation::Receive,$group,revision:$head['revision']);
$f->check($summary()['unread']===5 && !$call(Operation::Inbox,$all)['items'], 'One receipt records all five without opening');
$group['presentation']='opened';
foreach ($group['following'] as $i=>$entry) $group['following'][$i]['expected_revision']++;
$call(Operation::Receive,$group,revision:$head['revision']+1);
$f->check($summary()['unread']===0, 'One exact opening for the visible batch');
// The phone sleeps longer than the original alert. A download remains a link,
// never a decision. A timed-out question stays readable and cannot be answered.
foreach (['download','question'] as $kind) {
    $intent = ['request_id'=>$f->id('sleep-'.$kind)] + $reply;
    $intent['input']['content'] += $kind === 'download'
        ? ['actions'=>['layout'=>'card','items'=>[['kind'=>'download','label'=>'Get build','url'=>'https://example.org/build.apk']]]]
        : ['caption'=>true, 'parts'=>['interaction'], 'form'=>[['id'=>'action','kind'=>'single','label'=>'Studio','options'=>['Publish'],
            'required'=>true,'action'=>['key'=>'studio','version'=>1]]]];
    $sent = $tool($active['credential'],Operation::Send,$intent)['structuredContent']['result'];
    $f->sql("UPDATE message SET created_at=now()-interval '2 hours', expires_at=now()-interval '115 minutes' WHERE id=?",[$sent['id']]);
    $worker->reconcile();
    $one = $call(Operation::Inbox,$all)['items'][0];
    $f->check($one['message_id']===$sent['id'] && $summary()['unread']===1,'One delayed action');
    $call(Operation::Receive,['delivery_id'=>$one['id'],'presentation'=>'deferred'],revision:$one['revision']);
    $list = $call(Operation::History,$filter+['category'=>'interactions','limit'=>12]);
    $item = array_column($list['items'],null,'id')[$sent['id']];
    $f->check($item['recovered'] && ($kind==='download' ? $item['content']['actions']==$intent['input']['content']['actions']
        : strtotime($item['question_until'])<time()), 'Recovered action retained with original deadline');
    $f->registry->opened($ctx,$active['contact_point_id'],$sent['id']);
    $f->check($summary()['unread']===0,'Recovered action cleared exactly once');
}
// The first twenty fail the final sender audit.
for ($i=0; $i<20; $i++) {
    $invalid = $late('invalid-source-'.$i);
    $f->sql('UPDATE message_audit SET session_id=? WHERE message_id=?',[$f->id('changed-session'),$invalid['id']]);
}
$tail = $late('eligible-tail');
$f->check($summary()['unread']===1, 'Only deliverable messages count, even behind an ineligible page');
$f->check(array_column($call(Operation::Inbox,$all)['items'],'message_id')===[$tail['id']],
    'A full rejected page cannot hide a valid later delivery');
$backlog = [];
foreach (range(1,23) as $i) $backlog[] = $late('backlog-'.$i)['id'];
$f->check(array_column($call(Operation::Inbox,$all)['items'],'message_id')===array_slice($backlog,-20),
    'The device sees the latest page in chronological order across a large backlog');
$f->check($call(Operation::Inbox,$filter)['items'][0]['message_id']===$tail['id'], 'A peer queue retains FIFO order');
$late('revoked');
$f->sql('UPDATE access_context SET revoked_at=now() WHERE id=?', [$active['id']]);
$f->check(!$call(Operation::Inbox, $filter)['items'], 'Revoked sender blocks late access');
