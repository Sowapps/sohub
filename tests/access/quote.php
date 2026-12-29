<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Protocol\Operation;
use Sowapps\SoHub\Link\{AgentClient, SubmissionRequest, TmuxEditor};

$selected = ['in_reply_to'=>$answer['id'], 'content'=>$text('More details')+['dictation'=>'mixed']];
$call(Operation::Send,['content'=>$text('More details')+['dictation'=>'other']]+$selected,400);
$call(Operation::Send, ['in_reply_to'=>(string) Symfony\Component\Uid\Uuid::v7()]+$selected, 404);
$call(Operation::Send, ['target'=>['kind'=>'contact_point','id'=>$active['contact_point_id']]]+$selected, 400);
$call(Operation::Send, ['reply_context'=>['excerpt'=>'Forged']]+$selected, 400);
$request = $f->id('quoted');
$saved = $call(Operation::Send, $selected, 202, request:$request);
$call(Operation::Send,['content'=>$text('More details')]+$selected,409,request:$request);
$f->check($saved['in_reply_to']===$answer['id'], 'Bound to the selected reply');
$call(Operation::Send, ['in_reply_to'=>$message['id']]+$selected, 409, request:$request);
$delivery = $saved['deliveries'][0];
$dispatch = $effect(Operation::Dispatch, ['delivery_id'=>$delivery['id'],'instance'=>$f->id('live.run')],
    $delivery['revision'], $key);
$f->check($dispatch['reply_context'] === ['id'=>$answer['id'],'excerpt'=>'Synthetic reply'], 'Server supplied context');
$submit = fn (array $body) => SubmissionRequest::fromDispatch(['request_id'=>$request,'result'=>$body], $request);
$input = $submit($dispatch);
$literal = AgentClient::Codex->literal($input);
$f->check($input->dictation==='mixed' && $input->text==='More details'
    && str_contains($literal,'[Dictated and edited]'), 'Send the voice hint separately from the original text');
$f->check(str_contains($literal, $answer['id']) && str_contains($literal, 'Synthetic reply'), 'Delivered parent');
$f->check(str_contains(AgentClient::Claude->literal($input), $answer['id']), 'Same reference for both clients');
$dispatch['reply_context']['excerpt'] = "It's quoted";
$input = $submit($dispatch);
$line = AgentClient::context(TmuxEditor::bashLine($input->message, $input->text), $input, true);
$f->check(substr_count($line, "'")===2 && str_ends_with($line, "]'"), 'Quote stays inside Bash argument');
$dispatch['reply_context']['excerpt'] = "two\nlines";
$f->check($submit($dispatch) === null, 'No terminal control in reference');
unset($dispatch['reply_context']['excerpt']);
$dispatch['content']['text'] = '/exit';
$f->check(AgentClient::Codex->literal($submit($dispatch)) === null, 'Reply cannot bypass command guard');
$history = $call(Operation::History, $filter)['items'];
$f->check($history[0]['in_reply_to'] === $answer['id'] && $history[0]['content']['text'] === 'More details'
    && $history[0]['content']['dictation']==='mixed',
    'Reopening resolves the link and preserves unquoted content');

// A later message, even in a different thread, cannot overtake the claimed head.
$later = $call(Operation::Send, ['target'=>['kind'=>'contact_point','id'=>$active['contact_point_id']],
    'content'=>$text('Second message')], 202);
$next = ['delivery_id'=>$later['deliveries'][0]['id'],'instance'=>$f->id('live.run')];
$f->check(!$call(Operation::Poll, [], bearer:$key)['items'], 'No overtaking a claimed message');
$effect(Operation::Dispatch, $next, 1, $key, 409);
$effect(Operation::Acknowledge, ['delivery_id'=>$delivery['id'],'attempt_id'=>$dispatch['attempt_id'],
    'evidence'=>'deferred'], 2, $key);
$f->check(array_column($call(Operation::Poll, [], bearer:$key)['items'],'id') === [$delivery['id']],
    'Only deferred head is discoverable');
$effect(Operation::Dispatch, $next, 1, $key, 409);
$again = $effect(Operation::Dispatch, ['delivery_id'=>$delivery['id'],'instance'=>$next['instance']], 3, $key);
$effect(Operation::Acknowledge,['delivery_id'=>$delivery['id'],'attempt_id'=>$again['attempt_id'],
    'evidence'=>'transmitted'], 4, $key);
$f->check(array_column($call(Operation::Poll, [], bearer:$key)['items'],'id') === [$next['delivery_id']],
    'Following message is ready before first reply');
$effect(Operation::Dispatch, $next, 1, $key);

// A person continues their own message. It goes to the same session, with the reference, and never counts as its answer.
$own = $call(Operation::Send, ['in_reply_to'=>$saved['id'],'content'=>$text('One more thing')], 202);
$f->check($own['in_reply_to'] === $saved['id'], 'Bound to the own message');
$call(Operation::Send, ['in_reply_to'=>$own['id'],'content'=>$text('Too early')], 404);
$row = array_column($call(Operation::History, $filter)['items'],null,'id');
$f->check(!isset($row[$saved['id']]['answered']) && $row[$own['id']]['direction'] === 'outgoing', 'A continuation is not an answer');
$f->sql("UPDATE message SET expires_at = clock_timestamp() - interval '1 minute' WHERE id = ?", [$later['id']]);
$first = $own['deliveries'][0];
$sent = $effect(Operation::Dispatch, ['delivery_id'=>$first['id'],'instance'=>$next['instance']], $first['revision'], $key);
$f->check($sent['reply_context'] === ['id'=>$saved['id'],'excerpt'=>'More details'], 'The session reads which message is continued');
$f->check($tool($active['credential'], Operation::Send, ['request_id'=>$f->id('own.session'),'expires_at'=>$f->ids['write_time'],
    'input'=>['in_reply_to'=>$answer['id'],'content'=>$text('Unasked')]])['isError'], 'A session without the right to write first cannot use its own message for that');
