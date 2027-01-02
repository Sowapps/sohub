<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Http\Mcp\Tools;
use Sowapps\SoHub\Identity\{Delegations, Erasure};
use Sowapps\SoHub\Protocol\Operation;

$peerSub = ['arguments'=>['stream'=>'peer']]+$subscription;
$personalId = $subscribe($subscription)['result']['id'];
$peerId = $subscribe($peerSub)['result']['id'];
$before = count($receiver->attempts);
$peerThread = $tool($access,Operation::Peers)['items'][0]['id'];
// A cached catalogue must stay usable across a rights change. Compare the
// complete schemas on one grant and ask the same MCP endpoint for fresh rights.
$features = static function (?string $feature = null, bool $configured = true) use ($access,$eventRpc,$f): array {
    $request = ['name'=>Tools::FEATURES,'arguments'=>(object)($feature === null ? [] : ['feature'=>$feature])];
    $reply = $eventRpc($access,'tools/call',$request,Tools::FEATURES,$configured);
    $index = $reply['result']['structuredContent']['result'];
    $f->check($index['version'] === 1 && count($index['items']) > 0, 'Live feature index via MCP');
    return array_column($index['items'],null,'feature');
};
$catalogue = $rpc($access)['tools'];
$beforeAccess = $features();
$f->check($beforeAccess['agents']['status']==='available' && $beforeAccess['wake']['status']==='available'
    && $beforeAccess['inbox']['status']==='available' && $beforeAccess['terminal']['reason']==='unsupported',
    'An active dialogue allows both streams but grants no terminal control');
$f->check($features('wake',false)['wake']['reason']==='not_configured',
    'The absence of a callback service is distinct from a missing permission');
$f->registry->dialogues($f->id('phone'),(object)['action'=>'revoke','dialogue_id'=>$peerThread]);
$exists = fn ($key) => (bool)$f->sql('SELECT 1 FROM assistant_subscription WHERE id=?',[$key])->fetchColumn();
$f->check(!$exists($peerId) && $exists($personalId),'Only peer wake retired');
$f->check(isset($subscribe($peerSub)['error']),'No peer renewal after withdrawal');
$f->check(in_array(Operation::PeerSend->tool(),array_column($catalogue,'name'),true)
    && $rpc($access)['tools']===$catalogue, 'Retiring the last pair keeps the exact tool catalogue visible');
$afterAccess = $features();
$f->check($afterAccess['agents']['status']==='unavailable' && $afterAccess['agents']['reason']==='permission_required'
    && $afterAccess['wake']['status']==='partial' && $afterAccess['inbox']===$beforeAccess['inbox'],
    'Revocation updates feature summaries independently of the catalogue');
$streams = array_column($features('wake')['wake']['access'],null,'name');
$f->check($streams['personal']['allowed'] && !$streams['peer']['allowed']
    && $streams['peer']['reason']==='permission_required' && $streams['peer']['owner']==='owner'
    && $streams['peer']['remedy']!=='', 'Only the withdrawn stream reports a missing permission');
$denial = $rpc($access,Operation::PeerSend,$write('ended.peer',['dialogue_id'=>$peerThread,'text'=>'After']));
$refusal = json_decode($denial['content'][0]['text'],true,flags:JSON_THROW_ON_ERROR)['error'];
$f->check($denial['isError'] && !isset($denial['structuredContent']) && $refusal['code']==='forbidden'
    && !$refusal['retryable'] && $refusal['reason']===$afterAccess['agents']['reason'],
    'The cached peer tool refuses a write with the reason announced by the live index');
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
