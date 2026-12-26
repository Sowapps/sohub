<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Infrastructure\Database;
use Sowapps\SoHub\Link\TmuxEditor;
use Sowapps\SoHub\Protocol\{Fault, Operation};

require dirname(__DIR__, 2).'/scripts/refresh.php';
putenv('SOHUB_IMAGE_DIR=/tmp');
$instance = $f->id('upgrade');
$issued = $call(Operation::Register, ['instance'=>$instance,'sharing'=>true]+$registration, bearer:$otherHost['credential']);
$contact = $issued['contact_point_id'];
$go = $call(Operation::Send, ['target'=>['kind'=>'contact_point','id'=>$contact], 'content'=>$text('Hello')], 202);
$simulate($go, $instance, $otherHost['credential']);
$try = $f->sql('SELECT id FROM delivery_attempt WHERE delivery_id=?', [$go['deliveries'][0]['id']])->fetchColumn();
$owner = $f->sql('SELECT actor_id, organization_id FROM access_context WHERE id=?', [$ctx])->fetch(PDO::FETCH_ASSOC);
$pin = ['actor'=>$owner['actor_id'], 'org'=>$owner['organization_id'], 'label'=>$registration['name'],
    'contact'=>$contact, 'instance'=>$instance, 'deadline'=>$until, 'message'=>$go['id'], 'attempt'=>$try,
    'literal'=>hash('sha256', TmuxEditor::bashLine($go['id'], 'Hello'))];
$store = new Database($db);
$f->check(refreshDriver($store, $pin, false) === ['ready'=>true], 'Check has no credential');
$refused = function (array $candidate) use ($store, $f) {
    try {
        refreshDriver($store, $candidate, true);
        $f->check(false, 'Unexpected handover');
    } catch (Fault $denied) {
        $f->check($denied->status === 403, 'Wrong binding refused');
    }
};
foreach (['actor','org','contact','instance','message','attempt','literal','label'] as $name) {
    $refused([$name=>$f->id('wrong.'.$name)]+$pin);
}
$refused(['deadline'=>gmdate('c', time()+6000)]+$pin);
$f->sql('UPDATE access_context SET revoked_at=now() WHERE id=?', [$issued['id']]);
$refused($pin);
$f->sql('UPDATE access_context SET revoked_at=NULL WHERE id=?', [$issued['id']]);
$keys = refreshDriver($store, $pin, true);
$refused($pin);
$call(Operation::Poll, [], 401, bearer:$otherHost['credential']);
$f->check(!$call(Operation::Poll, [], bearer:$keys['host'])['items'], 'No replay in new driver');
$tool($issued['credential'], Operation::Send, $reply, 401);
$reply['input']['in_reply_to'] = $go['id'];
$reply['request_id'] = $f->id('upgrade.reply');
$saved = $tool($keys['session'], Operation::Send, $reply)['structuredContent']['result'];
$f->check($saved['in_reply_to'] === $go['id'] && $keys['recipient'] === $f->id('phone.point'), 'Same paired conversation');
$listed = array_column($call(Operation::Contacts, [])['items'], null, 'id');
$f->check(!array_diff(['image.receive.v1','turn.steer.v1','send.device.v1'], $listed[$contact]['capabilities']), 'New capabilities');

// A modern driver can be replaced only on the same thread, without widening scope.
$completed = ['completed_thread'=>hash('sha256','known.thread')]+$pin;
$refused($completed);
$f->sql('INSERT INTO session_thread (contact_id, thread_key) VALUES (?,?)', [$contact,$completed['completed_thread']]);
$f->check(refreshDriver($store,$completed,false) === ['ready'=>true], 'Legacy upgrade retained all six capabilities');
$f->sql("UPDATE contact_point SET capabilities=capabilities - 'image.receive.v1' WHERE id=?", [$contact]);
$refused($completed); // Missing capability.
$f->sql(<<<'SQL'
    UPDATE contact_point SET capabilities='["text.receive.v1","text.reply.v1","turn.steer.v1","image.receive.v1","sync.session.v1","send.device.v1"]'::jsonb
    WHERE id=?
    SQL,[$contact]);
$refused(['completed_thread'=>hash('sha256','wrong.thread')]+$completed);
$refused(['deadline'=>gmdate('c',time()+60)]+$completed);
$refused(['literal'=>hash('sha256','another message')]+$completed);
$queued = ['queued_thread'=>$completed['completed_thread']]+$pin;
// This earlier transmission already has a correlated answer.
$refused($queued);
$again = refreshDriver($store, $completed, true);
$call(Operation::Poll, [], 401, bearer:$keys['host']);
$f->check(!$call(Operation::Poll, [], bearer:$again['host'])['items'], 'No replay on completed turn');
$tool($keys['session'], Operation::Send, $reply, 401);
$f->check($again['recipient']===$keys['recipient'], 'Same phone after maintenance');
$pending = $call(Operation::Send, ['target'=>['kind'=>'contact_point','id'=>$contact], 'content'=>$text('Pending')], 202);
$refused($completed);
$f->check(count($call(Operation::Poll, [], bearer:$again['host'])['items'])===1, 'Pending delivery preserved');

$queuedInput = $pending['id'];
$simulate($pending, $instance, $again['host']);
$queuedPin = ['message'=>$queuedInput, 'attempt'=>$f->sql('SELECT id FROM delivery_attempt WHERE delivery_id=?',[$pending['deliveries'][0]['id']])->fetchColumn(),
    'literal'=>hash('sha256',TmuxEditor::bashLine($queuedInput,'Pending'))]+$queued;
$f->check(refreshDriver($store,$queuedPin,false) === ['ready'=>true], 'Only one proven native text queue item');
$refused(['queued_thread'=>hash('sha256','foreign')]+$queuedPin);
$refused(['completed_thread'=>$completed['completed_thread']]+array_diff_key($queuedPin,['queued_thread'=>true]));
$activePin = ['active_thread'=>$queuedPin['queued_thread']]+$queuedPin;
$refused($activePin);
unset($activePin['queued_thread']);
$f->check(refreshDriver($store,$activePin,false) === ['ready'=>true], 'Only the current exact text receipt');
$refused(['active_thread'=>hash('sha256','foreign')]+$activePin);
$refused(['literal'=>hash('sha256','wrong')]+$activePin);
$next = $call(Operation::Send, ['target'=>['kind'=>'contact_point','id'=>$contact], 'content'=>$text('??')], 202);
$refused($activePin);
$delivery = $next['deliveries'][0];
$dispatch = $effect(Operation::Dispatch, ['delivery_id'=>$delivery['id'],'instance'=>$instance],$delivery['revision'],$again['host']);
$refused($queuedPin);
$effect(Operation::Acknowledge, ['delivery_id'=>$delivery['id'],'attempt_id'=>$dispatch['attempt_id'],'evidence'=>'deferred'],$dispatch['revision'],$again['host']);
$rotate = refreshDriver($store,$queuedPin,true);
$call(Operation::Poll, [], 401, bearer:$again['host']);
$f->check(array_column($call(Operation::Poll, [], bearer:$rotate['host'])['items'],'id')===[$next['deliveries'][0]['id']], 'Queued input is never dispatched again');

require dirname(__DIR__,2).'/scripts/lease.php';
$lease = $rotate+['deadline'=>$until,'contact'=>$contact,'instance'=>$instance,'resume_thread'=>$completed['completed_thread']];
$denyLease = static function (array $candidate) use ($store) {
    try { continueLease($store,$candidate); }
    catch (Fault) { return; }
    throw new LogicException('Renewed another pairing');
};
foreach (['instance'=>$f->id('another.instance'),'recipient'=>$contact,'resume_thread'=>hash('sha256','another'),
    'host'=>$keys['host'],'session'=>$keys['session'],'deadline'=>gmdate('c',time()-1)] as $key=>$value) {
    $denyLease([$key=>$value]+$lease);
}
$pendingDelivery=$next['deliveries'][0]['id'];
$next=continueLease($store,$lease);
$f->check((int)$f->sql("SELECT count(*) FROM management_receipt WHERE operation='session.continue'
    AND intent->>'contact'=? AND result->>'valid_until'=?",[$contact,(string)$next])->fetchColumn()===1,'One receipt per continued lease');

$f->check($next===strtotime($until)+28800 && $next===continueLease($store,$lease),'One bounded extension on lost reply');
$f->check(array_column($call(Operation::Poll, [], bearer:$rotate['host'])['items'],'id')===[$pendingDelivery], 'Queue retained');
// The fixture starts one hour from expiry. Two eight-hour extensions are
// possible. A third would exceed the window and stale requests must fail.
$second = ['deadline'=>gmdate('c',$next)] + $lease;
$extended = continueLease($store,$second);
$f->check($extended===$next+28800 && continueLease($store,$second)===$extended,'Second extension and same retry');
$denyLease($lease);
$denyLease(['deadline'=>gmdate('c',$extended)]+$lease);
$f->check((int)$f->sql("SELECT count(*) FROM management_receipt WHERE operation='session.continue'
    AND intent->>'contact'=?",[$contact])->fetchColumn()===2,'Exactly two extension receipts');
$f->check(array_column($call(Operation::Poll, [], bearer:$rotate['host'])['items'],'id')===[$pendingDelivery], 'No replay across two renewals');
echo "Two live extensions, stale intent and early extension refusal passed.\n";
// An agent may finish an already transmitted request after the initiating
// phone view times out. This does not authorize an independent publication.
$issuer=$f->sql("SELECT issuer_id FROM managed_credential WHERE context_id=? AND kind='host'",[$otherHost['id']])->fetchColumn();
$expiry=$f->sql('SELECT expires_at FROM access_context WHERE id=?',[$issuer])->fetchColumn();
$f->sql("UPDATE access_context SET expires_at=now()-interval '1 minute' WHERE id=?",[$issuer]);
$denyLease($second);
$direct['request_id']=$f->id('no.viewer');
$f->check($tool($rotate['session'],Operation::Send,$direct)['isError'],'No new publication after viewer expiry');
$reply['input']['in_reply_to']=$queuedInput;
$reply['request_id']=$f->id('late.response');
$late=$tool($rotate['session'],Operation::Send,$reply);
$f->check(($late['structuredContent']['result']['in_reply_to']??null)===$queuedInput,'Original reply remains correlated after viewer expiry');
$f->sql('UPDATE access_context SET expires_at=? WHERE id=?',[$expiry,$issuer]);
echo "Expired viewer blocks standalone posts and preserves the existing reply route.\n";
// An outage spans the technical deadline. Only the matching live local
// controller may rotate both keys. A viewer withdrawal still wins.
$past=time()-120;
$f->sql("UPDATE access_context SET expires_at=to_timestamp(?) WHERE id IN (?,?)",[$past,$otherHost['id'],$issued['id']]);
$restart=['deadline'=>gmdate('c',$past),'until'=>time()+7200,'actor'=>$pin['actor'],'org'=>$pin['org'],
    'label'=>$pin['label'],'new_host'=>'sh_'.bin2hex(random_bytes(32)),'new_session'=>'sh_'.bin2hex(random_bytes(32))]+$lease;
$denyRestart = static function (array $candidate) use ($store) {
    try { restartLease($store,$candidate); }
    catch (Fault) { return; }
    throw new LogicException('Unexpected technical recovery');
};
foreach (['actor','org','instance','contact','recipient','resume_thread','label'] as $name) {
    $denyRestart([$name=>$f->id('wrong.'.$name)]+$restart);
}
$denyRestart(['session'=>$keys['session']]+$restart);
$f->sql("UPDATE access_context SET expires_at=now()-interval '1 minute' WHERE id=?",[$issuer]);
$denyRestart($restart);
$f->sql("UPDATE access_context SET expires_at=? WHERE id=?",[$expiry,$issuer]);
$f->check(restartLease($store,$restart,true)==='old','Reconcile an outage before rotation');
$f->check(restartLease($store,$restart)===$restart['until'] && restartLease($store,$restart)===$restart['until'],
    'Identical private renewal after a lost response');
$f->check(restartLease($store,$restart,true)==='new','Reconcile an outage after rotation');
$denyRestart(['new_session'=>'sh_'.bin2hex(random_bytes(32))]+$restart);
$call(Operation::Poll, [], 401, bearer:$rotate['host']);
$tool($rotate['session'],Operation::Send,$reply,401);
$f->check(array_column($call(Operation::Poll, [], bearer:$restart['new_host'])['items'],'id')===[$pendingDelivery],
    'Same queue and no repeat after expiry');
echo "Exact session recovered past deadline, retired keys refused, original queue retained.\n";
$lease = ['deadline'=>gmdate('c',$restart['until']),'host'=>$restart['new_host'],'session'=>$restart['new_session']]+$lease;
$next = $restart['until'];
$f->sql("UPDATE access_context SET expires_at=now()-interval '1 minute' WHERE id=?",[$issued['id']]);
$denyLease($lease);
$f->sql("UPDATE access_context SET expires_at=to_timestamp(?),revoked_at=now() WHERE id=?",[$next,$issued['id']]);
$denyLease($lease);
$denyRestart($restart);
echo "Live lease extension, lost response, wrong client, retired keys and withdrawal passed.\n";
