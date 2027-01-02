<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Protocol\Operation;

$peerStream = ['arguments'=>['stream'=>'peer']]+$subscription;
$peerHandle = $subscribe($peerStream)['result']['id'];
$initial = $tool($access,Operation::Peers)['items'][0]['id'];
$extra = $call(Operation::Register, ['name'=>'Another peer','valid_until'=>$until,'sharing'=>true,
    'outbound'=>true,'thread_key'=>hash('sha256','extra'),'instance'=>$f->id('test.extra')],bearer:$key);
$manage($approval($subject->source,$extra['contact_point_id']));
$otherThread = array_column($tool($access,Operation::Peers)['items'],'id','peer_id')[$extra['contact_point_id']];
$pending = $tool($agent['credential'],Operation::PeerSend,
    $write('event.first',['dialogue_id'=>$initial,'text'=>'First']));
$claimed = ['id'=>$peerHandle,'context'=>$subject->id,'message_id'=>$pending['id'],'occurred'=>$event['timestamp'],
    'sealed'=>$f->sql('SELECT sealed FROM assistant_subscription WHERE id=?',[$peerHandle])->fetchColumn()];
$beforePeers = count($receiver->attempts);
$f->registry->dialogues($f->id('phone'),(object)['action'=>'revoke','dialogue_id'=>$initial]);
$f->check($latest()['peer']==='granted' && $subscriptions->send($claimed)===0
    && count($receiver->attempts)===$beforePeers,'Another active dialogue cannot validate a withdrawn wake');
$incoming = $tool($extra['credential'],Operation::PeerSend,
    $write('event.extra',['dialogue_id'=>$otherThread,'text'=>'Second']));
// A retry deadline controls the write, never the wake for an accepted message.
$f->sql("UPDATE assistant_subscription SET starts_at=now()-interval '3 days',expires_at=now()
    WHERE id=?",[$peerHandle]);
$f->sql("UPDATE agent_dialogue_message SET created_at=now()-interval '2 days',
    expires_at=now()-interval '47 hours' WHERE id=?",[$incoming['id']]);
$queue->tick();
$f->check(count($receiver->attempts)===$beforePeers,'No expired callback');
$f->check($subscribe($peerStream)['result']['id']===$peerHandle,'Resume the exact peer subscription');
$beforePeers = count($receiver->attempts);
$queue->tick();
$queue->tick();
$f->check(count($receiver->attempts)===$beforePeers+1
    && json_decode($receiver->attempts[$beforePeers][1],true)['data']['message_id']===$incoming['id'],
    'A second explicit pair still wakes its assistant after the first pair is withdrawn');
$f->check($latest()['peer_wake']==='callback accepted' && $latest()['peer_collection']==='no request observed',
    'Renewal and acceptance of a peer callback do not prove a read');
require __DIR__.'/assistant-subjects.php';
$f->check($latest()['peer_collection']==='entry requested' && $latest()['peer_exchange']==='no reply observed','A reply to a different topic cannot satisfy the latest one');
$tool($access,Operation::PeerSend,$write('probe.reply.b',$thread+['text'=>'Reçu B','in_reply_to'=>$alternate['id']]));
$f->check($latest()['peer_exchange']==='reply recorded','The peer reply has its own proof');
