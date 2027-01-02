<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Identity\{Delegations, Erasure};
use Sowapps\SoHub\Protocol\Operation;

$peerSub = ['arguments'=>['stream'=>'peer']]+$subscription;
$personalId = $subscribe($subscription)['result']['id'];
$peerId = $subscribe($peerSub)['result']['id'];
$before = count($receiver->attempts);
$peerThread = $tool($access,Operation::Peers)['items'][0]['id'];
$f->registry->dialogues($f->id('phone'),(object)['action'=>'revoke','dialogue_id'=>$peerThread]);
$exists = fn ($key) => (bool)$f->sql('SELECT 1 FROM assistant_subscription WHERE id=?',[$key])->fetchColumn();
$f->check(!$exists($peerId) && $exists($personalId),'Only peer wake retired');
$f->check(isset($subscribe($peerSub)['error']),'No peer renewal after withdrawal');
$f->check(in_array(Operation::PeerSend->tool(),array_column($rpc($access)['tools'],'name'),true),
    'Retiring the last pair keeps the tool visible');
$f->check($rpc($access,Operation::PeerSend,$write('ended.peer',['dialogue_id'=>$peerThread,'text'=>'After']))['isError'],
    'An ended pair cannot send');
$f->check($tool($access,Operation::Inbox,['scope'=>'all'])['items']!==[], 'Personal inbox remains available');
$call(Operation::Send,$send($subject->source,'Withdraw before next tick'),202);
$credentials = new Delegations($store);
$beforeWithdraw = count(array_filter($diagnostic->inspect($client)['grants'],
    fn ($row) => $row['connection']==='withdrawn' && $row['peer']==='withdrawn'));
$credentials->withdraw($login,$subject->delegation);
$withdrawn = array_filter($diagnostic->inspect($client)['grants'],
    fn ($row) => $row['connection']==='withdrawn' && $row['peer']==='withdrawn');
$f->check(count($withdrawn)===$beforeWithdraw+1,
    'Retired grants do not appear active');
$queue->tick();
$f->check(!$exists($personalId) && count($receiver->attempts)===$before,'Withdrawal removes pending wake');
$rpc($access,Operation::Inbox,[],401);
$rpc($access,Operation::Send,$write('withdrawn',$send($phone,'After')),401);
$deny(fn () => $issuer->exchange(['client_id'=>$client,'grant_type'=>'refresh_token','resource'=>$resource,
    'refresh_token'=>$monitor['refresh_token']]));
$f->check(!$f->sql('SELECT 1 FROM allowed_contact WHERE context_id=? AND contact_id=?',
    [$resume($device),$subject->source])->fetchColumn(), 'Withdrawn session stays absent after login');
$call(Operation::Send,$send($subject->source,'Unavailable'),404);
$f->check(count($tool($token,Operation::Peers)['items'])===1,'Separate grant survives');
$issuer->revoke($client,$pair['refresh_token']);
$f->check((bool)$f->sql('SELECT revoked_at FROM agent_dialogue WHERE id=?',[$dialogue])->fetchColumn(),
    'Provider withdrawal closes its peer dialogue');
$rpc($token,Operation::History,[],401);
$f->sql("UPDATE access_context SET expires_at=now()-interval '1 second' WHERE id=?",[$id]);
$call(Operation::Send,$send($context->source,'Expired'),404);
require __DIR__.'/assistant-account.php';
$active = $redeem(['chat','events']);
$last = $eventRpc($active['access_token'],'events/subscribe',$subscription)['result']['id'];
$f->check($exists($last),'Subscription exists just before account closure');
$f->sql('UPDATE person_access SET super_administrator=true WHERE actor_id=?',[$f->id('second')]);
$f->sql('INSERT INTO organization_administrator VALUES (?,?)',[$org,$f->id('second')]);
$f->sql('UPDATE person_access SET usable=false WHERE actor_id=?',[$actor]);
$retention = array_fill_keys($f->sql('SELECT organization_id FROM membership WHERE actor_id=?',[$actor])
    ->fetchAll(PDO::FETCH_COLUMN),0);
(new Erasure($store))->execute($actor,$retention,true);
$f->check(!$exists($last),'Erasure removes an active subscription');
$f->check(!$f->sql('SELECT 1 FROM assistant_registration WHERE client_id=?',[$client])->fetchColumn()
    && !$f->sql('SELECT enabled FROM relying_party WHERE id=?',[$client])->fetchColumn(),
    'Erasure retires the client and removes phone binding');
