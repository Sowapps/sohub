<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Protocol\Operation;

$filterReply = ['contact_point_id'=>$cloud->source,'sessions'=>'continuous','limit'=>1,'message_id'=>$reply['id']];
$replyPage = fn () => $call(Operation::History,$filterReply)['items'][0];
$phoneQueue = fn () => $call(Operation::Inbox,['contact_point_id'=>$cloud->source])['items'];
$expireTrial($reply['id']);
$f->sql("UPDATE delivery SET state='expired',revision=revision+1 WHERE message_id=?",[$reply['id']]);
$f->sql('DELETE FROM delivery_work WHERE delivery_id IN (SELECT id FROM delivery WHERE message_id=?)',[$reply['id']]);
$old = $replyPage();
$f->check(!empty($old['recoverable']) && !isset($old['content']), 'Late reply needs a real receipt');
$entry = $phoneQueue()[0];
$confirm = ['delivery_id'=>$entry['id']];
$f->sql('DELETE FROM allowed_contact WHERE context_id=? AND contact_id=?',[$cloud->id,$phone]);
$call(Operation::Receive,$confirm,404,revision:$entry['revision']);
$f->check(!$phoneQueue() && empty($replyPage()['recoverable']), 'Lost sender access blocks a stale retry');
$f->sql('INSERT INTO allowed_contact VALUES (?,?,?)',[$org,$cloud->id,$phone]);
$call(Operation::Receive,$confirm,revision:$entry['revision']);
$call(Operation::Receive,$confirm,404,revision:$entry['revision']);
$f->check($latest()['returned']==='client receipt','Recovered response confirmed by phone client');
$readBack = $replyPage();
$f->check(!$phoneQueue() && $readBack['recovered'] && $readBack['content']['text']==='Reply'
    && !isset($readBack['recoverable']), 'One original body after a delayed receipt');
