<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Protocol\Operation;

// Force a retry without sleeping or changing the clock used by other tests.
$retryNow = fn ($key) => $f->sql('UPDATE assistant_notification SET next_at=now()
    WHERE message_id=? AND next_at IS NOT NULL',[$key]);
$lastAttempt = static fn () => $receiver->attempts[array_key_last($receiver->attempts)];
$failure = $redeem(['chat','peer','events']);
$temporary = $failure['access_token'];
$trial = $f->registry->view($identify($temporary));
$renewal = ['refresh_token'=>$failure['refresh_token'],'grant_type'=>'refresh_token','client_id'=>$client,'resource'=>$resource];
$reference = $eventRpc($temporary,'events/subscribe',$subscription)['result']['id'];
$receiver->status = 503;
$missed = $call(Operation::Send,$send($trial->source,'Retry once'),202);
$queue->tick();
$firstAttempt = $lastAttempt();
$retryNow($missed['id']);
$capped = new \Sowapps\SoHub\Infrastructure\AssistantWakeSettings(...(['maxAttempts'=>1]+(array)$settings));
$cappedSender = new \Sowapps\SoHub\Infrastructure\AssistantSubscriptions($store,
    new \Sowapps\SoHub\Application\AssistantNotification($receiver), $testMaster, $capped);
$previousAttempts = count($receiver->attempts);
(new \Sowapps\SoHub\Infrastructure\AssistantWakeQueue($store,$cappedSender))->tick();
$f->check(count($receiver->attempts)===$previousAttempts,'Lowered limit prevents a scheduled retry');
$f->check($latest()['wake']==='attempt pending','Transient failure schedules a retry');
$renewed = $issuer->exchange($renewal)['access_token'];
$receiver->status = 200;
$rotated = $subscription;
$rotated['delivery']['secret'] = 'whsec_'.base64_encode(random_bytes(32));
$f->check($eventRpc($renewed,'events/subscribe',$rotated)['result']['id']===$reference,
    'Rotation preserves subscription identity');
$retryNow($missed['id']);
$queue->tick();
[$retryHeaders,$retryBody] = $lastAttempt();
$f->check($retryBody===$firstAttempt[1] && $retryHeaders[1]===$firstAttempt[0][1]
    && substr_count($retryHeaders[3],'v1,')===2,'Stable retry during signing key overlap');

$receiver->status = 429;
$late = $call(Operation::Send,$send($trial->source,'Already read'),202);
$queue->tick();
$attempts = count($receiver->attempts);
foreach ($tool($renewed,Operation::Inbox,['scope'=>'all'])['items'] as $entry) {
    $tool($renewed,Operation::Receive,['expected_revision'=>$entry['revision']]
        + $write('trial.'.$entry['id'],['delivery_id'=>$entry['id']]));
}
$tool($renewed,Operation::Send,$write('incident.answer',['content'=>$content('Confirmed'),'in_reply_to'=>$late['id']]));
$retryNow($late['id']);
$queue->tick();
$f->check(count($receiver->attempts)===$attempts,'No delayed wake after receipt or on own answer');
$receiver->status = 200;
$peerSubscription = ['arguments'=>['stream'=>'peer']]+$subscription;
$peerRef = $eventRpc($renewed,'events/subscribe',$peerSubscription)['result']['id'];
$threadId = $tool($renewed,Operation::Peers)['items'][0]['id'];
$sent = $tool($renewed,Operation::PeerSend,$write('test.peer',['dialogue_id'=>$threadId,'text'=>'Probe']));
$attempts = count($receiver->attempts);
$queue->tick();
$f->check(count($receiver->attempts)===$attempts,'No self-wake on peer send');
$received = $tool($agent['credential'],Operation::PeerSend,
    $write('test.peer.reply',['dialogue_id'=>$threadId,'text'=>'Returned','in_reply_to'=>$sent['id']]));
$receiver->status = 413;
$queue->tick();
$f->check(json_decode($lastAttempt()[1],true)['data']['message_id']===$received['id'],'Exact incoming peer reference');
$retryNow($received['id']);
$queue->tick();
$f->check(count($receiver->attempts)===$attempts+1,'Rejected payload is not retried');
$receiver->status = 410;
$call(Operation::Send,$send($trial->source,'Destination retired'),202);
$queue->tick();
$f->check(!$f->sql('SELECT 1 FROM assistant_subscription WHERE id=?',[$reference])->fetchColumn()
    && $f->sql('SELECT 1 FROM assistant_subscription WHERE id=?',[$peerRef])->fetchColumn(),
    'Gone removes only the affected destination');

// A lost refresh response followed by replay invalidates the entire original grant.
$deny(fn () => $issuer->exchange($renewal));
$rpc($renewed,Operation::Inbox,[],401);
$f->check(!$f->sql('SELECT 1 FROM assistant_subscription WHERE id=?',[$peerRef])->fetchColumn(),
    'Refresh reuse retires wake as well as tokens');

// Withdrawal during dispatch cannot unsend a request. Its result cannot recreate a retry.
$receiver->status = 200;
$race = $redeem(['chat','events'])['access_token'];
$target = $f->registry->view($identify($race));
$eventRpc($race,'events/subscribe',$subscription);
$raceId = $call(Operation::Send,$send($target->source,'In flight'),202)['id'];
$receiver->duringSend = fn () => $issuer->revoke($client,$race);
$receiver->status = 503;
$attempts = count($receiver->attempts);
$queue->tick();
$receiver->duringSend = null;
$receiver->status = 200;
$retryNow($raceId);
$queue->tick();
$f->check(count($receiver->attempts)===$attempts+1
    && !$f->sql('SELECT 1 FROM assistant_notification WHERE message_id=?',[$raceId])->fetchColumn(),
    'A late response cannot restore a revoked subscription');
