<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Infrastructure\{Database, SessionWindow};
use Sowapps\SoHub\Protocol\Operation;

$keep = ['sessions'=>'retained'];
$contact = $active['contact_point_id'];
$read = fn () => $call(Operation::History, $filter+$keep);
$list = fn () => array_column($call(Operation::Contacts, $keep)['items'], null, 'id');
$before = $list()[$contact];
$renew = ['resume_contact'=>$contact,'name'=>$registration['name']]+$enroll;
$call(Operation::Enroll, $renew, 404);
$f->check($before['session_until'] === $until && !isset($before['archived_at']), 'Original expiry');
$call(Operation::History, $keep, 400);
$call(Operation::Contacts, $keep, 403, 'other');
$page = $call(Operation::Contacts, ['limit'=>1]+$keep);
$call(Operation::Contacts, ['cursor'=>$page['next_cursor']], 400);
$call(Operation::Contacts, ['cursor'=>$page['next_cursor']]+$keep);
$f->sql("UPDATE access_context SET expires_at=now()-interval '1 minute' WHERE id=?", [$active['id']]);
$f->check(!in_array($contact,$contacts()) && !$call(Operation::History, $filter)['items'], 'Live views remain closed');
$closed = $list()[$contact];
$f->check(isset($closed['archived_at']) && !$closed['capabilities'] && $closed['availability']==='offline', 'Read-only');
$f->check($read()['items'][0]['content']['text'] === 'Synthetic reply', 'Owner history after expiry');
$call(Operation::Send, ['in_reply_to'=>$answer['id'],'content'=>$text('No transfer')],404);
$call(Operation::Register, ['instance'=>$f->id('live.run')]+$registration,409,bearer:$key);
$nextHost = $call(Operation::Enroll, $renew);
$call(Operation::Enroll, ['device_id'=>$f->id('remote')]+$renew, 404);
$fresh = $call(Operation::Register, ['instance'=>$f->id('renewed')]+$registration,bearer:$nextHost['credential']);
$f->check($fresh['contact_point_id'] !== $contact && !$call(Operation::History,
    ['contact_point_id'=>$fresh['contact_point_id']]+$keep)['items'], 'A new instance starts empty');
$call(Operation::End, ['instance'=>$f->id('live.run'),'contact_point_id'=>$contact],bearer:$key);
$f->check(count($read()['items'])===2,'End keeps the original history');
$store = new Database($db);
$restore = fn ($to) => $store->transaction(fn () => SessionWindow::restore($store, $ctx, $to));
$restore($f->id('other'));
$f->check(!$f->sql('SELECT 1 FROM allowed_contact WHERE context_id=? AND contact_id=?',
    [$f->id('other'),$contact])->fetchColumn(), 'Another source cannot recover grants');
$f->sql('UPDATE access_context SET revoked_at=now() WHERE id=?', [$host['id']]);
$call(Operation::Enroll, $renew, 404);
$f->check(!isset($list()[$contact]) && !$read()['items'], 'Host withdrawal ends archive access');
