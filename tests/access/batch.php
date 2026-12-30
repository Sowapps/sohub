<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Infrastructure\{CurrentAccess,Database,HostLink};
use Sowapps\SoHub\Protocol\{Fault,Operation};
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Uid\Uuid;

$instance = $f->id('batch.instance');
$prior = getenv('SOHUB_IMAGE_DIR');
putenv('SOHUB_IMAGE_DIR='.__DIR__);
try {
    $session = $call(Operation::Register,['instance'=>$instance,'images'=>true,'sharing'=>true,'outbound'=>true,
        'queue_status'=>true,'withheld_status'=>true]+$registration,bearer:$key);
} finally {
    putenv($prior === false ? 'SOHUB_IMAGE_DIR' : 'SOHUB_IMAGE_DIR='.$prior);
}
$target = $session['contact_point_id'];
// Only the attachment reference is needed here. Native byte transfer has its own terminal test.
$photo = $f->id('batch.photo');
$f->sql(<<<'SQL'
    INSERT INTO message_image (id,organization_id,source_id,target_id,instance_id,storage_id,size_bytes,digest,received,media)
    VALUES (?,?,?,?,?,?,1,?,1,'image/png')
    SQL, [$photo,$f->id('home'),$f->id('phone.point'),$target,$instance,$f->id('batch.storage'),hash('sha256','x')]);
$send = fn (string $body, array $extras=[]) => $call(Operation::Send,[
    'target'=>['kind'=>'contact_point','id'=>$target], 'content'=>$text($body)+$extras],202);
$history = fn () => array_column($call(Operation::History,
    ['contact_point_id'=>$target,'sessions'=>'continuous'])['items'], null, 'id');
$poll = fn () => $call(Operation::Poll,[],bearer:$key)['items'];
$claim = fn (array $sent, ?string $request=null, int $status=202, ?int $limit=5, bool $replies=false) =>
    $call(Operation::Dispatch, ['delivery_id'=>$sent['deliveries'][0]['id'],'instance'=>$instance]
        + ($limit===null ? [] : ['batch_limit'=>$limit]) + ($replies ? ['batch_replies'=>true] : []),
        $status,bearer:$key,request:$request,
        revision:$sent['deliveries'][0]['revision']);
$acknowledge = fn (array $attempt, string $evidence, ?string $request=null, int $status=200) =>
    $call(Operation::Acknowledge, ['delivery_id'=>$attempt['id'],'attempt_id'=>$attempt['attempt_id'],'evidence'=>$evidence],
        $status,bearer:$key,request:$request,revision:$attempt['revision']);
$signal = function (array $milestones, int $age, int $expected=200) use ($f,$api,$target,$instance,$key): void {
    $request = Request::create(Operation::Activity->path(),'POST',
        server:['HTTP_AUTHORIZATION'=>'Bearer '.$key,'CONTENT_TYPE'=>'application/json'],
        content:json_encode(['request_id'=>(string) Uuid::v7(), 'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',time()+5),
            'input'=>$milestones+['client'=>'codex','state'=>'working','contact_point_id'=>$target,
                'instance'=>$instance,'observed_at'=>gmdate('Y-m-d\TH:i:s\Z',time()-$age)]], JSON_THROW_ON_ERROR));
    $f->check($api->handle($request)->getStatusCode()===$expected, 'Only the native anchor reports activity');
};
$sent = [];
foreach (range(1,5) as $i) $sent[] = $send("Batch $i",$i===3 ? ['images'=>[$photo]] : []);
$ids = array_column($sent,'id');
$approval = $send('Plan 1 · Go!');
$after = $send('After approval');
$offer = $poll();
$f->check(count($offer)===1 && $offer[0]['batch_limit']===5 && $offer[0]['batch_replies']===true
    && $offer[0]['id']===$sent[0]['deliveries'][0]['id'],
    'One ordered stream advertises optional grouping');
$dispatch = $f->id('batch.dispatch');
$head = $claim($sent[0],$dispatch);
$reader = ['contact_point_id'=>$target, 'instance'=>$instance];
$original = fn (string $message,int $status=200) =>
    $call(Operation::Original, $reader+['message_id'=>$message],$status,bearer:$key);
$original($ids[0],404);
$group = [$head,...$head['following']];
$f->check(array_column($group,'message_id')===$ids && count(array_unique(array_column($group,'attempt_id')))===5
    && count(array_unique(array_column($group,'submit_before')))===1 && $group[2]['content']['images']===[$photo],
    'Five independent attempts in order under one deadline');
$replay = $claim($sent[0],$dispatch,200);
$f->check($replay['attempt_id']===$head['attempt_id'] && !isset($replay['content']) && !isset($replay['following']),
    'Replaying a reservation returns no actionable content');
$claim($sent[0],$dispatch,409,null);
$acknowledge($group[2],'transmitted',status:404);
$f->check(!$poll(), 'An unresolved group blocks later messages');
$store = new Database($db);
$imageAccess = function (string $attempt) use ($store,$host,$ids): bool {
    try {
        $store->transaction(fn () => HostLink::authorizeImage($store,(new CurrentAccess($store))->current($host['id']),
            $attempt,$ids[2]));
        return true;
    } catch (Fault $denied) {
        if ($denied->status !== 404) throw $denied;
        return false;
    }
};
$f->check($imageAccess($group[2]['attempt_id']) && !$imageAccess($head['attempt_id']),
    'Only the third attempt can retrieve its image');
$ackId = $f->id('batch.proof');
$proof = $acknowledge($head,'transmitted',$ackId);
$retrieved = $original($ids[0]);
$f->check(array_column($retrieved['messages'],'message_id')===$ids
    && $retrieved['recipient_id']===$f->id('phone.point')
    && $retrieved['messages'][2]['content']['images']===[$photo]
    && $retrieved['messages'][2]['attempt_id']===$group[2]['attempt_id']
    && !isset($history()[$ids[0]]['started_at']), 'Original ordered input and attachments without starting work');
$original($ids[1],404);
$lookup = $reader + ['message_id'=>$ids[0]];
$call(Operation::Original,$lookup,404);
$call(Operation::Original,$lookup,404,bearer:$otherHost['credential']);
foreach ($reader as $field=>$value) {
    $call(Operation::Original,[$field=>$f->id('foreign.'.$field)]+$lookup,404,bearer:$key);
}
$f->check($proof===$acknowledge($head,'transmitted',$ackId) && !$imageAccess($group[2]['attempt_id']),
    'One idempotent acknowledgement closes every image grant');
$signal(['queued_messages'=>[$ids[1]]],9,404);
$signal(['referenced_message'=>$ids[1]],8,404);
$signal(['retrieved_message'=>$ids[1]],8,404);
$signal(['referenced_message'=>$ids[0],'queued_messages'=>[$ids[0]]],8);
$queued = $history();
$signal(['started_message'=>$ids[0],'retrieved_message'=>$ids[0]],7);
$started = $history();
foreach ($ids as $id) {
    $f->check(isset($queued[$id]['referenced_at'],$started[$id]['retrieved_at'])
        && !isset($queued[$id]['retrieved_at']) && ($queued[$id]['group_reference']??null)===($id===$ids[0]?null:$ids[0]),
        'The delivered group has one recovery reference and independent receipt phases');
    $f->check(isset($queued[$id]['transmitted_at'],$queued[$id]['queued_at'],$started[$id]['started_at'])
        && !isset($queued[$id]['started_at']) && !isset($started[$id]['answered'])
        && $started[$id]['deliveries'][0]['state']==='transmitted','Queue and start are independent per message');
}
$answerTo = ['request_id'=>$f->id('batch.answer'),'expires_at'=>$f->ids['write_time'],
    'input'=>['in_reply_to'=>$ids[0],'content'=>$text('One answer')]];
$f->check($tool($active['credential'],Operation::Send,$answerTo)['isError'], 'A different session cannot answer');
$replyId = $tool($session['credential'],Operation::Send,$answerTo)['structuredContent']['result']['id'];
$f->check($tool($session['credential'],Operation::Send,$answerTo)['structuredContent']['result']['id']===$replyId,
    'Lost answer confirmation does not create another message');
$signal(['started_message'=>$ids[1]],6,404);
$signal(['started_message'=>$ids[0],'queued_messages'=>[$approval['id']]],6,404);
$signal(['started_message'=>$ids[0]],6);
$pending = $history();
$f->check(!isset($pending[$replyId]['reply_sources']) && !isset($pending[$replyId]['content']),
    'No hidden reply metadata before delivery');
$incoming = $call(Operation::Inbox,['contact_point_id'=>$target])['items'];
$f->check(count($incoming)===1 && $incoming[0]['message_id']===$replyId, 'One reply for the whole turn');
$call(Operation::Receive,['delivery_id'=>$incoming[0]['id']],revision:$incoming[0]['revision']);
$done = $history();
foreach ($ids as $id) {
    $f->check($pending[$id]['deliveries'][0]['state']==='received' && isset($pending[$id]['received_at'])
        && !isset($pending[$id]['answered']) && ($done[$id]['answered']??false), 'Only device receipt proves an answer');
}
$f->check($done[$replyId]['in_reply_to']===$ids[0] && $done[$replyId]['reply_sources']===$ids
    && !isset($done[$approval['id']]['answered']), 'The answer references all and only the five authorized inputs');
$go = $claim($approval);
$f->check(!isset($go['following']), 'An approval remains separate');
$acknowledge($go,'transmitted');
$tail = $send('Second after approval');
$plain = $claim($after,limit:null);
$f->check(!isset($plain['following']), 'A legacy request gets one message');
$acknowledge($plain,'transmitted');
$second = $send('After retry');
$partial = $claim($tail);
$f->check(count($partial['following'])===1, 'A partial group does not wait for five');
$acknowledge($partial,'deferred');
$next = $poll()[0];
$tail['deliveries'][0]['revision'] = $next['revision'];
$retry = $claim($tail);
$f->check(!isset($retry['following']), 'A proven deferral falls back to one');
$acknowledge($retry,'transmitted');
$signal(['withheld_message'=>$tail['id']],5);
$state = $history();
$f->check(isset($state[$tail['id']]['withheld_at']) && !isset($state[$second['id']]['withheld_at']),
    'A deferred attempt can never propagate a later individual milestone');
$second['deliveries'][0]['revision'] = $poll()[0]['revision'];
$acknowledge($claim($second),'transmitted');
$legacy = $send('Legacy boundary');
$cited = $call(Operation::Send,['in_reply_to'=>$replyId,'content'=>$text('Concerning your reply')],202);
$middle = $send('Unquoted');
$last = $call(Operation::Send,['in_reply_to'=>$ids[1],'content'=>$text('Another detail')],202);
$legacyHead = $claim($legacy);
$f->check(!isset($legacyHead['following']), 'An older batch client stops before a quote');
$acknowledge($legacyHead,'transmitted');
$token = $f->id('batch.citations');
$quoted = $claim($cited,$token,replies:true);
$f->check($quoted['reply_context']===['id'=>$replyId,'excerpt'=>'One answer']
    && array_column($quoted['following'],'message_id')===[$middle['id'],$last['id']]
    && !isset($quoted['following'][0]['reply_context'])
    && $quoted['following'][1]['reply_context']===['id'=>$ids[1],'excerpt'=>'Batch 2'],
    'Server-supplied contexts stay with their own messages across an unquoted member');
$claim($cited,$token,409);
$recovered = $claim($cited,$token,200,replies:true);
$f->check($recovered['attempt_id']===$quoted['attempt_id'] && !isset($recovered['content'])
    && !isset($recovered['following']) && !isset($recovered['reply_context']), 'Replay cannot expose or resubmit quotes');
$acknowledge($quoted,'transmitted');
$originalQuotes = $original($cited['id'])['messages'];
$f->check(array_column($originalQuotes,'message_id')===[$cited['id'],$middle['id'],$last['id']]
    && $originalQuotes[0]['reply_context']===$quoted['reply_context'] && !isset($originalQuotes[1]['reply_context'])
    && $originalQuotes[2]['reply_context']===$quoted['following'][1]['reply_context']
    && $original($ids[0])===$retrieved,'Later delivery and a reply preserve the earlier group and every quotation');
$plan = ['key'=>'AT','version'=>2,'title'=>'One decision','progress'=>'0 → 100%','duration'=>'30 min',
    'lots'=>[['name'=>'Check','result'=>'One turn','duration'=>'30 min']]];
$form = [['id'=>'decision','kind'=>'single','label'=>'Plan AT · version 2','required'=>true,'options'=>['GO','Review'],'plan'=>$plan]];
$content = $text('**Report**') + ['parts'=>['images','interaction'],'caption'=>true,'images'=>[$photo],'form'=>$form];
$publish = fn (array $body,string $parent,string $key) => $tool($session['credential'],Operation::Send,
    ['request_id'=>$f->id($key),'expires_at'=>$f->ids['write_time'],'input'=>['content'=>$body,'in_reply_to'=>$parent]]);
$f->check($publish($content,$tail['id'],'wrong-attachment')['isError'], 'Only the actual image parent can authorize a reference');
foreach ([['parts'=>['interaction']],['parts'=>['interaction','interaction']],['images'=>[$photo,$photo]],
    ['answers'=>[['id'=>'decision','values'=>['GO']]]],['timing'=>'steer']] as $i=>$bad) {
    $f->check($publish($bad+$content,$ids[0],'bad-'.$i)['isError'], 'Reject ambiguous projections and answers');
}
$f->check($publish($content,$ids[2],'wrong-anchor')['isError'], 'A member cannot replace the anchor of one native turn');
$post = $publish($content,$ids[0],'valid-plan');
$f->check(!($post['isError']??false), 'Session replies with caption, original attachment and interaction');
$planId = $post['structuredContent']['result']['id'];
$signal(['withheld_message'=>$ids[0]],4);
$continued = $history();
foreach ($ids as $id) {
    $f->check(!isset($continued[$id]['withheld_at']) && $continued[$id]['deliveries']===$done[$id]['deliveries'],
        'Further linked replies leave the entire received batch unchanged');
}
$f->check($publish($content,$ids[0],'valid-plan')['structuredContent']['result']['id']===$planId
    && $publish(['caption'=>false]+$content,$ids[0],'valid-plan')['isError'], 'Replay distinguishes the fallback from Markdown');
$delivery = $call(Operation::Inbox,['contact_point_id'=>$target])['items'][0];
$call(Operation::Receive,['delivery_id'=>$delivery['id']],revision:$delivery['revision']);
$card = $history()[$planId];
$preview = fn () => array_column($call(Operation::Contacts, ['sessions'=>'retained'])['items'], null, 'id')[$target]['preview'];
$f->check(!isset($preview()['literal']) && $preview()['text']==='**Report**', 'An authored caption takes precedence over the generated plan text');
$f->check($card['content']==$content && $card['in_reply_to']===$ids[0] && $card['reply_sources']===$ids,
    'The combined response cites all members and carries only one body');
$decision = ['in_reply_to'=>$planId,'content'=>$text('Plan AT · version 2: "GO"')+['answers'=>[['id'=>'decision','values'=>['GO']]]]];
$decisionKey = $f->id('batch.decision');
$accepted = $call(Operation::Send,$decision,202,request:$decisionKey);
$f->check($call(Operation::Send,$decision,200,request:$decisionKey)['id']===$accepted['id'],
    'Recovering a lost GO receipt cannot create a second decision');
$f->check($preview()['literal']===true && $preview()['text']==='GO · One decision · v2', 'The matching GO preview uses the received title and revision');
$call(Operation::Send,$decision,409);
$acknowledge($claim($accepted),'transmitted');
$answer = $original($accepted['id'])['messages'][0];
$f->check($answer['content']['answers']===$decision['content']['answers'] && $answer['reply_context']['id']===$planId
    && $original($accepted['id'])['messages']===[$answer], 'Reopening a typed answer preserves its question without replay');
$call(Operation::Send,$decision,409);
$item=['label'=>'Get Android','url'=>'https://example.test/a.apk','kind'=>'download'];
$links=fn(array $link)=>$text('**Latest build**')+['actions'=>['layout'=>'card','items'=>[$link]]];
foreach (['javascript:void(0)','http://example.test','https://user@example.test','https://a.test/ path'] as $i=>$url) {
    $f->check($publish($links(['url'=>$url]+$item),$ids[0],'invalid-url-'.$i)['isError'], 'Unsafe URL refused');
}
$f->check($publish($links(['icon'=>'link']+$item),$ids[0],'wrong-icon')['isError'], 'Misleading icon refused');
$link=$publish($links($item),$ids[0],'card');
$f->check(!($link['isError']??false),'Session publishes an HTTPS download');
$f->check($publish($links(['label'=>'Changed']+$item),$ids[0],'card')['isError'], 'A changed label changes the request');
$delivery=$call(Operation::Inbox,['contact_point_id'=>$target])['items'][0];
$call(Operation::Receive,['delivery_id'=>$delivery['id']],revision:$delivery['revision']);
$matched=$call(Operation::History,['contact_point_id'=>$target,'category'=>'interactions','query'=>'android']);
$f->check(count($matched['items'])===1 && $matched['items'][0]['content']['actions']['items'][0]==$item,
    'Interactions include buttons searchable by their label');
$tree = ['title'=>'Contents','items'=>[
    ['name'=>'Project','level'=>1,'expanded'=>true,'icon'=>'cube'],
    ['name'=>'Sources','level'=>2,'expanded'=>true],
    ['name'=>'App','level'=>3,'expanded'=>true,'icon'=>'folder'],
    ['name'=>'Entry','level'=>4,'icon'=>'sheet'],
]];
$treeMessage = $text('The entry point is in App.') + ['tree'=>$tree];
$call(Operation::Send,['target'=>['kind'=>'contact_point','id'=>$target],'content'=>$treeMessage],403);
$posted = $publish($treeMessage,$ids[0],'tree');
$treeId = $posted['structuredContent']['result']['id'];
$f->check($publish($treeMessage,$ids[0],'tree')['structuredContent']['result']['id']===$treeId,
    'An identical tree can recover its receipt');
$delivery=$call(Operation::Inbox,['contact_point_id'=>$target])['items'][0];
$call(Operation::Receive,['delivery_id'=>$delivery['id']],revision:$delivery['revision']);
$f->check($history()[$treeId]['content']==$treeMessage && $history()[$treeId]['in_reply_to']===$ids[0],
    'One linked message carries the full four-level tree');
$treeMessage['tree']['items'][1]['expanded']=false;
$f->check($publish($treeMessage,$ids[0],'tree')['isError'], 'Changed expansion changes intent');
$f->check($publish($treeMessage+$links($item),$ids[0],'tree-actions')['isError'], 'No actions in a tree');
foreach ([['level'=>2], ['name'=>"Bad\nlabel"], ['icon'=>'other'], ['url'=>'https://example.test']] as $i=>$bad) {
    $treeMessage['tree']['items'][0]=$bad+$tree['items'][0];
    $f->check($publish($treeMessage,$ids[0],'bad-tree-'.$i)['isError'], 'Reject invalid tree fields');
}
$f->sql('UPDATE message SET withdrawn_at=clock_timestamp() WHERE id=?',[$middle['id']]);
$original($cited['id'],404);
$f->check($original($ids[0])===$retrieved, 'Withdrawal invalidates the entire affected group only');
$f->sql('DELETE FROM allowed_contact WHERE context_id=? AND contact_id=?',[$f->id('phone'),$target]);
$f->check(!$history(), 'Withdrawing the peer also removes every reference');
$original($ids[0],403);
