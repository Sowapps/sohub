<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Protocol\Operation;

// Two independent topics, one pair. Use the same application calls as a
// delegated terminal. Neither the phone nor a personal message is the source.
$probe = 'ADP · SoHub · essai demandé par le titulaire · A';
$author = $extra['credential'];
$thread = ['dialogue_id'=>$otherThread];
$request = $write('probe.subject.a',$thread+['text'=>$probe]);
$topic = $tool($author,Operation::PeerSend,$request)['id'];
$f->check($tool($author,Operation::PeerSend,$request)['id']===$topic,'Same mandate retry, one entry');
$long = str_repeat('🦊',2048);
$alternate = $tool($author,Operation::PeerSend,$write('probe.subject.b',$thread+['text'=>$long]));
$last = $tool($access,Operation::Peers,$thread+['paged'=>true]);
$f->check($last['messages'][array_key_last($last['messages'])]['text']===$long,'Complete Unicode entry');
$lookup = $thread+['message_id'=>$topic,'receipts'=>true];
$f->check($tool($access,Operation::Peers,$lookup)['messages'][0]['text']===$probe,'Requested exact topic');
$answer = $write('probe.reply',$thread+['text'=>'Reçu A','in_reply_to'=>$topic]);
$only = $tool($access,Operation::PeerSend,$answer);
$f->check($tool($access,Operation::PeerSend,$answer)===$only,'Only one retry result');
$history = $tool($author,Operation::Peers,$thread+['receipts'=>true,'paged'=>true]);
$entries = array_column($history['messages'],null,'id');
$f->check(isset($entries[$topic]['requested_at']) && !isset($entries[$alternate['id']]['requested_at'])
    && $entries[$only['id']]['source_id']===$subject->source && $entries[$only['id']]['in_reply_to']===$topic,
    'No false receipt or cross-topic reply');
foreach ([$alternate['id'],$incoming['id']] as $seen) {
    $tool($access,Operation::Peers,['message_id'=>$seen]+$lookup);
}
