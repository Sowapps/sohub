<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Infrastructure\Database;
use Sowapps\SoHub\Infrastructure\Queue\{HeldMessages, ScheduledWorker};

$store = new Database($db);
$worker = new ScheduledWorker($store);
$send = 'messages.send.v1';
$poll = fn () => $f->api('host','deliveries.poll.v1',200)['result']['items'];
$when = fn (int $offset) => gmdate('Y-m-d\TH:i:s\Z',time()+$offset);
$write = $f->write('lifetime.limit','Use before closing');
$write['input']['message_expires_at'] = $when(-60);
$f->api('phone',$send,410,$write,'expired');
$write['input']['message_expires_at'] = null;
$f->api('phone',$send,400,$write,'invalid_input');
$write['input']['message_expires_at'] = $when(120);
$limit = $write['input']['message_expires_at'];
$receipt = $f->api('phone',$send,202,$write)['result'];
$f->check($receipt['expires_at']===$write['expires_at'] && $receipt['message_expires_at']===$limit
    && $poll()[0]['expires_at']===$limit, 'A short message deadline bounds the relay independently of the write');
$f->check($f->api('phone',$send,200,$write)['result']===$receipt, 'The same deadline replays the original receipt');
$other = $write;
$other['input']['message_expires_at'] = $when(600);
$f->api('phone',$send,409,$other,'request_conflict');
unset($other['input']['message_expires_at']);
$f->api('phone',$send,409,$other,'request_conflict');
$f->check((new HeldMessages($store))->tick()===0, 'A queue hold cannot extend the sender’s choice');
$f->api('host','deliveries.dispatch.v1',400,[
    'request_id'=>$f->id('lifetime.dispatch'),'expires_at'=>$write['expires_at'],'expected_revision'=>1,
    'input'=>['delivery_id'=>$receipt['deliveries'][0]['id'],'instance'=>$f->id('agent.run')],
], 'invalid_input');
$f->sql("UPDATE message SET expires_at=now()-interval '1 second' WHERE id=?",[$receipt['id']]);
$worker->reconcile();
$get = $f->api('phone','messages.get.v1?message_id='.$receipt['id'],200)['result'];
$f->check(!$poll() && $get['deliveries'][0]['state']==='expired' && $get['message_expires_at']===$limit,
    'Expired delivery is absent from the relay and retains the original choice');

$ordinary = $f->write('lifetime.permanent','Ordinary conversation');
$plain = $f->api('phone',$send,202,$ordinary)['result'];
$f->check(!isset($plain['message_expires_at']) && $plain['expires_at']===$ordinary['expires_at']
    && $f->sql("SELECT expires_at='infinity' AND requested_until=?::timestamptz FROM message WHERE id=?",
        [$ordinary['expires_at'],$plain['id']])->fetchColumn(), 'Existing clients get durable conversation by default');
$f->sql("UPDATE message SET requested_until=now()-interval '1 hour' WHERE id=?",[$plain['id']]);
$worker->reconcile();
$rows = array_column($f->api('phone','messages.list.v1',200)['result']['items'],null,'id');
$f->check(!isset($rows[$plain['id']]['message_expires_at']) && strtotime($rows[$plain['id']]['expires_at'])<time()
    && $rows[$receipt['id']]['message_expires_at']===$limit, 'History keeps the request and sender deadlines separate');
$pending = $poll();
$f->check(count($pending)===1 && $pending[0]['id']===$plain['deliveries'][0]['id']
    && strtotime($pending[0]['expires_at'])>time(), 'A live relay receives a finite dispatch window after request expiry');
$accepted = $f->api('host','deliveries.dispatch.v1',202,[
    'request_id'=>$f->id('lifetime.later'),'expires_at'=>$when(60),'expected_revision'=>1,
    'input'=>['delivery_id'=>$pending[0]['id'],'instance'=>$pending[0]['instance']],
])['result'];
$f->check($accepted['message_id']===$plain['id'], 'Only the original ordinary message is handed over');

$f->sql("UPDATE delivery SET state='unknown' WHERE message_id=?",[$plain['id']]);
$long = $f->write('lifetime.long','A longer delivery window');
$long['input']['message_expires_at'] = $when(90000);
$f->api('phone',$send,410,['expires_at'=>$when(-60)]+$long,'expired');
$chosen = $f->api('phone',$send,202,$long)['result'];
$f->check($chosen['message_expires_at']===$long['input']['message_expires_at']
    && $chosen['expires_at']===$long['expires_at'], 'A longer delivery window never extends the write window');
$f->check(array_column($poll(),'id')===[$chosen['deliveries'][0]['id']], 'An old uncertain send cannot block or repeat');
$f->sql("UPDATE message SET created_at=now()-interval '2 days' WHERE id=?",[$chosen['id']]);
$f->sql("UPDATE access_context SET expires_at=now()-interval '1 day' WHERE id=?",[$f->id('phone')]);
$f->check(array_column($poll(),'id')===[$chosen['deliveries'][0]['id']], 'Natural sign-in end preserves accepted text');
$f->sql("UPDATE access_context SET revoked_at=now() WHERE id=?",[$f->id('phone')]);
$f->check(!$poll(), 'Explicit revocation still blocks delivery');
$f->sql('UPDATE access_context SET revoked_at=NULL, expires_at=? WHERE id=?',[$when(3600),$f->id('phone')]);
