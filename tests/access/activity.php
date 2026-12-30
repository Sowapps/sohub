<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Protocol\Operation;

$keep = ['sessions'=>'retained'];
$see = fn () => $call(Operation::History, $filter+$keep)['activity'] ?? [];
$contact = $active['contact_point_id'];
$report = function (string $state, int $age, int $expected=200, array $extras=[], ?string $bearer=null)
    use ($f,$contact,$api,$key): void {
    $payload = ['request_id'=>(string) Symfony\Component\Uid\Uuid::v7(),
        'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',time()+5),
        'input'=>$extras+['contact_point_id'=>$contact,'instance'=>$f->id('live.run'),
            'client'=>'Codex','server'=>'Atlas','project'=>'Sample','state'=>$state,
            'observed_at'=>gmdate('Y-m-d\TH:i:s\Z',time()-$age)]];
    $request = Symfony\Component\HttpFoundation\Request::create(Operation::Activity->path(),'POST',
        server:['HTTP_AUTHORIZATION'=>'Bearer '.($bearer??$key),'CONTENT_TYPE'=>'application/json'],
        content:json_encode($payload));
    $result = $api->handle($request);
    $f->check($result->getStatusCode()===$expected,'Report '.$state.' status '.$result->getStatusCode().' expected '.$expected);
    if ($expected===200) $f->check($api->handle($request)->getStatusCode()===200,'Repeat report');
};
$db->exec('LISTEN sohub_change');
$report('idle',8);
$event = $db->getNotify(PDO::FETCH_ASSOC,500);
$payload = json_decode($event['payload'],true);
$f->check(array_keys($payload) === ['o','p'] && $payload['p']===$f->id('phone.point'),'Signal only the device');
$report('idle',7);
$f->check(!$db->getNotify(PDO::FETCH_ASSOC,50),'No heartbeat signal');
$db->exec('UNLISTEN sohub_change');
$f->check($see()['state']==='idle','Live status visible');
$report('working',6,404,['instance'=>$f->id('other-instance')]);
$report('working',6,404,bearer:$otherHost['credential']);
$report('permission',5);
$incident=fn ()=>$f->sql('SELECT intervention FROM session_activity WHERE contact_id=?',[$contact])->fetchColumn();
$old=$incident();
$report('permission',4);
$f->check($old && $incident()===$old,'One continuing alert');
$report('idle',7,409);
$report('idle',0,400,['project'=>'/home/private']);
$report('unknown',0,400,['draft'=>'secret']);
$report('permission',3,400,['permission_offer'=>true]);
$report('permission',3,200,['incident'=>$f->id('another-dialog'),'permission_offer'=>true]);
$bound = fn () => $f->sql('SELECT permission_offer FROM session_activity WHERE contact_id=?',[$contact])->fetchColumn();
$f->check($bound(),'New report carries a bound offer');
$report('permission',2);
$f->check($bound(),'A compatible heartbeat cannot make a retired offer eligible');
$report('permission',1,200,['incident'=>$f->id('another-dialog')]);
$f->check($f->sql('SELECT permission_offer FROM session_activity WHERE contact_id=?',[$contact])->fetchColumn(),
    'Activity binds the incident to an exact driver offer');
$f->check($incident()===$f->id('another-dialog'),'Adjacent distinct dialog gets its own alert');
$report('working',2,400,['incident'=>$old]);
$report('working',0);
$f->check(!$incident() && $see()['state']==='working','Clear approval');
$items=$call(Operation::Contacts, $keep+['query'=>'Atlas'])['items'];
$f->check(count($items)===1 && $items[0]['activity']['project']==='Sample','Folder visible to owner');
$f->check(!isset($call(Operation::History,$filter)['activity']),'No unrequested details');
$f->sql("UPDATE session_activity SET observed_at=now()-interval '16 seconds'");
$f->check($see()['state']==='unknown','Stale observation');

$otherSession = $call(Operation::Register, ['instance'=>$f->id('another.run'),'queue_status'=>true,
    'steering'=>true,'withheld_status'=>true]+$registration,bearer:$otherHost['credential']);
$otherContact = $otherSession['contact_point_id'];
$report('idle',9,200,['contact_point_id'=>$otherContact,'instance'=>$f->id('another.run'),
    'client'=>'Claude','project'=>'Journal','server'=>'Orion'],$otherHost['credential']);
$found = $call(Operation::Contacts, $keep+['query'=>'journal'])['items'];
$f->check(count($found)===1 && $found[0]['id']===$otherContact,'Two same-name sessions have separate metadata');
$deliver = fn ($id,$body,$timing=null) => $call(Operation::Send, ['target'=>['kind'=>'contact_point','id'=>$id],
    'content'=>$text($body)+($timing ? ['timing'=>$timing] : [])],202);
$left = $deliver($contact,'Left desk');
$right = $deliver($otherContact,'Right desk');
foreach ([[$key,$left,$right],[$otherHost['credential'],$right,$left]] as [$token,$own,$otherMessage]) {
    $inbox = json_encode($call(Operation::Poll, [], bearer:$token)['items']);
    $f->check(str_contains($inbox,$own['deliveries'][0]['id']) && !str_contains($inbox,$otherMessage['deliveries'][0]['id']),
        'Concurrent recipients may only poll their own delivery');
}
// The host cannot report an obstruction against a neighbour or provide half an observation.
$reason=['steer_reason'=>'queue','steer_blocked_message'=>$left['id']];
$report('working',9,404,['steer_blocked_message'=>$right['id']]+$reason);
$report('working',9,400,['steer_reason'=>'queue']);
$report('working',9,400,['steer_blocked_message'=>$left['id']]);
// The linked reply in replies.php reached the phone while the host still
// observes the same input. It can renew presence but cannot backfill a start.
$answeredInput = ['started_message'=>$message['id']];
$report('working',9,200,$answeredInput);
$f->check($see()['state']==='working','A received input does not suppress the next heartbeat');
$report('working',8,200,$reason);
$f->check(array_column($call(Operation::History,$filter)['items'],null,'id')[$left['id']]['steer_reason']==='queue',
    'An observed queue hold is distinct from a start');
// Milestones are scoped to this host, instance and acknowledged message.
$queue = ['client'=>'codex','queued_messages'=>[$left['id']]];
$start = ['client'=>'codex','started_message'=>$left['id']];
$report('working',7,404,$queue);
$report('working',7,404,['referenced_message'=>$left['id']]);
$simulate($left,$f->id('live.run'),$key);
$report('working',7,400,$queue+$start);
$latest = fn () => array_column($call(Operation::History,$filter)['items'],null,'id')[$left['id']];
$priorSample = $see();
$report('idle',7,404,['queued_messages'=>[$left['id'],$right['id']]]+$queue+$answeredInput);
$f->check($see()===$priorSample && !isset($latest()['queued_at']),'A foreign reference rolls back the entire report');
$report('working',7,404,['retrieved_message'=>$right['id']]+$queue);
$report('working',7,200,['referenced_message'=>$left['id'],'retrieved_message'=>$message['id']]+$queue+$answeredInput);
$f->check($see()['observed_at']>$priorSample['observed_at'],'Repeated reports of the same turn keep presence fresh');
$queued = $latest();
$f->check(isset($queued['referenced_at']) && !isset($queued['retrieved_at']) && !isset($queued['group_reference']),
    'A reference is not proof of the complete text');
$f->check(isset($queued['queued_at']) && !isset($queued['started_at']) && !isset($queued['answered']),
    'Queue does not imply processing');
$f->sql("UPDATE contact_point SET capabilities=capabilities || '[\"turn.steer.v1\"]'::jsonb WHERE id=?",[$contact]);
$f->registry->force($ctx, $left['id']);
$f->registry->force($ctx, $left['id']);
$before=$call(Operation::Poll, [], bearer:$key);
$after=$call(Operation::Poll, ['hub_queue'=>$contact], bearer:$key);
$f->check(!isset($before['steer_message']) && ($after['steer_message']??null)===$left['id']
    && !in_array($left['deliveries'][0]['id'],array_column($after['items'],'id'),true),
    'Signal a queued input only to an opted-in host, without a second dispatch');
$f->check(!isset($call(Operation::Poll, ['hub_queue'=>$contact], bearer:$otherHost['credential'])['steer_message']),
    'Queue signals stay on the original binding');
$report('working',6,200,['queued_messages'=>[$message['id']],'retrieved_message'=>$left['id']]+$start);
$received = array_column($call(Operation::History,$filter)['items'],null,'id')[$message['id']];
$f->check(isset($received['retrieved_at']) && $received['deliveries'][0]['state']==='received',
    'A late retrieval after reply does not reopen a delivery');
$f->check($received['answered'] && !isset($received['started_at']) && !isset($received['queued_at']),
    'Only live milestones in a mixed sample take effect');
$f->check(!isset($call(Operation::Poll, ['hub_queue'=>$contact], bearer:$key)['steer_message']),
    'Starting ends a queue intervention');
$began = $latest();
$f->check(isset($began['retrieved_at']) && $began['referenced_at']===$queued['referenced_at'],
    'Retrieval can accompany a confirmed native start');
$f->check(isset($began['started_at']) && $began['queued_at']===$queued['queued_at']
    && $began['deliveries'][0]['state']==='transmitted','Start does not imply a reply');
$report('working',5,200,$queue);
$f->check($latest()['started_at']===$began['started_at'],'A later queue sample cannot undo processing');
$withheld = ['client'=>'codex','withheld_message'=>$left['id']];
$report('working',4,400,$withheld+$start);
$report('working',4,404,['withheld_message'=>$right['id']]+$withheld);
$report('working',4,200,$withheld);
$held = $latest();
$f->check(isset($held['withheld_at']) && !isset($held['answered']) && $held['started_at']===$began['started_at']
    && $held['deliveries'][0]['state']==='transmitted','Mixed input keeps the reply on the host');
$report('idle',3,200,$withheld+['retrieved_message'=>$left['id'],'referenced_message'=>$left['id']]);
$f->check($latest()['retrieved_at']===$began['retrieved_at'] && $latest()['referenced_at']===$queued['referenced_at'],
    'Repeated receipt after local intervention preserves each first observation');
$f->check($latest()['withheld_at']===$held['withheld_at'], 'The first local intervention time is stable');
// An independent client reports only evidence on its own registered instance.
$alternate = ['contact_point_id'=>$otherContact,'instance'=>$f->id('another.run'),'client'=>'External runner'];
$simulate($right,$alternate['instance'],$otherHost['credential']);
$report('working',7,404,$alternate+$answeredInput,$otherHost['credential']);
$report('working',6,200,$alternate+['queued_messages'=>[$right['id']]],$otherHost['credential']);
$report('working',5,404,$alternate+['withheld_message'=>$left['id']],$otherHost['credential']);
$report('idle',4,200,$alternate+['withheld_message'=>$right['id']],$otherHost['credential']);
$report('idle',2,400,['client'=>'External runner','withheld_message'=>$left['id']]);
// A request to steer can become a separate client input. Only its host can attest the queue.
$queuedIds = [];
foreach (['First follow-up','Second follow-up'] as $body) {
    $sent = $deliver($otherContact,$body,'steer');
    $queuedIds[] = $sent['id'];
    $report('working',3,404,$alternate+['queued_messages'=>$queuedIds],$otherHost['credential']);
    $call(Operation::Poll, [], bearer:$otherHost['credential']);
    $simulate($sent,$alternate['instance'],$otherHost['credential']);
}
$batch = ['queued_messages'=>$queuedIds];
$report('working',2,404,['client'=>'codex']+$batch);
$report('working',2,400,['client'=>'External runner']+$batch);
$report('working',2,200,$alternate+$batch,$otherHost['credential']);
$followUpHistory = array_column($call(Operation::History,['contact_point_id'=>$otherContact])['items'],null,'id');
foreach ($queuedIds as $queuedId) {
    $item = $followUpHistory[$queuedId];
    $f->check(isset($item['queued_at']) && !isset($item['started_at']) && $item['content']['timing']==='steer',
        'The receipt records actual queuing independently of requested timing');
}
$headers = ['HTTP_AUTHORIZATION'=>'Bearer test-web-phone','HTTP_X_SOHUB_VIEW'=>$ctx];
$live = fn ($h) => $web->handle(Symfony\Component\HttpFoundation\Request::create($origin.'/app/live','GET',server:$h));
$f->check($live($headers)->getStatusCode()===204,'Polling when no hub is configured');
putenv('SOHUB_MERCURE_PUBLIC_URL=https://example.test/.well-known/mercure');
putenv('MERCURE_SUBSCRIBER_JWT_KEY='.bin2hex(random_bytes(32)));
$f->check($live(['HTTP_X_SOHUB_VIEW'=>$f->id('other')]+$headers)->getStatusCode()===403,'Other view rejected');
$grant = json_decode($live($headers)->getContent(),true);
$f->check(isset($grant['token']) && $grant['expires']<=time()+60 &&
    str_ends_with($grant['topic'],':'.$f->id('phone.point')),'Private browser grant with a short deadline');

$connection = static fn ($viewer, $id) => \Sowapps\SoHub\Infrastructure\LocalEnrollment::connection(
    new \Sowapps\SoHub\Infrastructure\Database($db),$viewer,$id);
$f->check($connection($ctx,$f->id('enroll'))==='linked', 'Issued offer has an active session');
$f->check($connection($f->id('other'),$f->id('enroll'))===null, 'Foreign enrollment is hidden');
$db->beginTransaction();
$f->sql('UPDATE host_binding SET revoked_at=now() WHERE context_id=?',[$host['id']]);
$f->check($connection($ctx,$f->id('enroll'))==='approved', 'Different host with the same name cannot confirm a withdrawn binding');
$db->rollBack();

// Compress a minute of two connectors and an open browser into one real budget window.
// Charge the full fallback cost even if a fresh private stream could skip a read.
$shared = $f->id('busy-window');
$f->sql('INSERT INTO request_budget (id, capacity, window_seconds) VALUES (?,180,60)',[$shared]);
$hosts = [$host['id']=>$key,$otherHost['id']=>$otherHost['credential']];
$f->sql('UPDATE access_context SET budget_id=? WHERE id IN (?,?,?)',[$shared,$ctx,...array_keys($hosts)]);
require __DIR__.'/live-load.php';

// Only the active instance can advertise a separate client queue. Discovery and
// dispatch each opt in. A legacy poll cannot turn it into guidance or idle wait.
(function () use ($f,$contact,$call,$key,$report,$text,$keep,$ctx): void {
    $request = $f->id('native-send');
    $content = ['target'=>['kind'=>'contact_point','id'=>$contact], 'content'=>$text('Follow up')+['timing'=>'native']];
    $send = fn(int $expected) => $call(Operation::Send,$content,$expected,request:$request);
    $send(409);
    $report('working',0,200,['native_queue'=>true]);
    $visible = fn() => in_array('turn.native.v1',array_column($call(Operation::Contacts,$keep)['items'],'capabilities','id')[$contact],true);
    $f->check($visible(),'Live adapter offers a separate client queue');
    $delivery = $send(202)['deliveries'][0]['id'];
    $f->check(!$call(Operation::Poll,[],bearer:$key)['items'],'No offer to a legacy adapter');
    $poll = $call(Operation::Poll,['native_queue'=>$contact],bearer:$key)['items'];
    $f->check(count($poll)===1 && $poll[0]['native_queue'] && !isset($poll[0]['guide_at']),'Native mode does not request guidance');
    $input = ['delivery_id'=>$delivery,'instance'=>$f->id('live.run')];
    $call(Operation::Dispatch,$input,409,bearer:$key,revision:$poll[0]['revision']);
    $row = $call(Operation::Dispatch,$input+['native_queue'=>true],202,bearer:$key,revision:$poll[0]['revision']);
    $f->check($row['content']['timing']==='native','Queue intent survives dispatch');
    $call(Operation::Acknowledge,['delivery_id'=>$row['id'],'attempt_id'=>$row['attempt_id'],
        'evidence'=>'transmitted'],bearer:$key,revision:$row['revision']);
    $next = $call(Operation::Send,$content,202);
    $call(Operation::Send,['target'=>$content['target'],'content'=>$text('Later guidance')+['timing'=>'steer']],202);
    $poll = $call(Operation::Poll,['native_queue'=>$contact],bearer:$key)['items'];
    $f->check(count($poll)===1 && $poll[0]['native_queue'],'Later guidance does not convert an explicit native choice');
    $f->registry->force($ctx,$next['id']);
    $poll = $call(Operation::Poll,['native_queue'=>$contact],bearer:$key)['items'];
    $f->check(count($poll)===1 && !isset($poll[0]['native_queue']) && isset($poll[0]['guide_at']),'Explicit force changes one pending choice');
    $input['delivery_id'] = $next['deliveries'][0]['id'];
    $call(Operation::Dispatch,$input+['native_queue'=>true],409,bearer:$key,revision:$poll[0]['revision']);
    $forced = $call(Operation::Dispatch,$input,202,bearer:$key,revision:$poll[0]['revision']);
    $f->check($forced['content']['timing']==='steer','Forced dispatch carries effective timing');
    $f->sql("UPDATE session_activity SET observed_at=now()-interval '16 seconds' WHERE contact_id=?",[$contact]);
    $f->check(!$visible() && $send(200)['deliveries'][0]['id']===$delivery,'Expired capability still permits identical receipt recovery');
    $call(Operation::Send,$content,409);
})();
$f->sql("UPDATE request_budget SET used=0,resets_at=now()+interval '60 seconds' WHERE id=?",[$shared]);
$at = array_fill_keys(array_keys($hosts),0);
for ($second=0; $second<60; ++$second) {
    foreach ($hosts as $id=>$bearer) {
        if ($at[$id] <= $second) {
            $response = $api->handle(Symfony\Component\HttpFoundation\Request::create(Operation::Poll->path(),
                server:['HTTP_AUTHORIZATION'=>'Bearer '.$bearer]));
            $f->check($response->getStatusCode()===200,'Shared poll remains admitted');
            $interval=(int)$response->headers->get('SoHub-Idle-Seconds');
            $f->check(in_array($interval,[2,6],true),'Keep the idle delay within the two-host range');
            $at[$id] = $second+$interval;
        }
        // Activity heartbeat, sharing check and empty continuous sync heartbeat.
        foreach ([7,6,30] as $interval) if ($second%$interval===0) $f->registry->admit($id);
    }
    foreach ([2,5] as $interval) if ($second%$interval===0) $f->registry->admit($ctx);
}
$used=(int)$f->sql('SELECT used FROM request_budget WHERE id=?',[$shared])->fetchColumn();
$f->check($used>0 && $used<=144,'Two connectors plus fallback browser leave room for a burst');
for ($i=0; $i<6; ++$i) $deliver($i%2 ? $otherContact : $contact,'Burst '.$i);
$f->check((int)$f->sql('SELECT used FROM request_budget WHERE id=?',[$shared])->fetchColumn()===$used+6,
    'All six sends consume the same budget');
echo "Two connectors and browser used $used of 180 admissions before six additional sends.\n";

$testBudget = $f->id('capture-window');
$f->sql('INSERT INTO request_budget (id, capacity, window_seconds) VALUES (?,180,60)',[$testBudget]);
$f->sql('UPDATE access_context SET budget_id=? WHERE id=?',[$testBudget,$host['id']]);
foreach ([1=>1,90=>2,126=>6,180=>6] as $number=>$expected) {
    $f->sql("UPDATE request_budget SET used=?, resets_at=now()+interval '60 seconds' WHERE id=?",[$number-1,$testBudget]);
    $sample = $api->handle(Symfony\Component\HttpFoundation\Request::create(Operation::Poll->path(),
        server:['HTTP_AUTHORIZATION'=>'Bearer '.$key]));
    $f->check($sample->getStatusCode()===200 && (int)$sample->headers->get('SoHub-Idle-Seconds')===$expected,
        'Only idle polls should back off as pressure rises');
}
$denied = $api->handle(Symfony\Component\HttpFoundation\Request::create(Operation::Poll->path(),
    server:['HTTP_AUTHORIZATION'=>'Bearer '.$key]));
$f->check($denied->getStatusCode()===429,'The original limit remains in effect');
echo "Idle poll reserve and unchanged admission limit passed.\n";
