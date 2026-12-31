<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Infrastructure\{Database, CurrentAccess, TerminalImage};
use Sowapps\SoHub\Http\TerminalImages;
use Sowapps\SoHub\Protocol\{Fault, Operation};
use Symfony\Component\HttpFoundation\Request;

(function () use ($f,$db,$host,$contact,$grant,$origin,$active): void {
    $store = new Database($db);
    $relay = new TerminalImage($store);
    $access = new CurrentAccess($store);
    $viewer = $f->id('phone');
    $other = $f->id('other');
    $instance = $f->id('live.run');
    $claim = fn () => $relay->poll($host['id'],$contact,$instance);
    $poll = fn () => $claim()?->ticket;
    $request = fn ($id) => $store->transaction(fn () => $relay->request($access->current($id),$contact));
    $take = fn ($id,$key) => $store->transaction(fn () => $relay->take($access->current($id),$key));
    $refuse = function (callable $call, int $code=404) use ($f) {
        try { $call(); } catch (Fault $error) {
            $f->check($error->status===$code,'Unexpected terminal image refusal');
            return;
        }
        throw new RuntimeException('Unexpected image grant');
    };
    $refuse(fn () => $relay->poll($host['id'],$contact,$f->id('wrong.run')));
    $f->check($poll()===null,'No unsolicited capture');
    $refuse(fn () => $request($viewer));
    $grant('phone',Operation::Configure);
    $grant('other',Operation::Configure);
    $refuse(fn () => $request($other));
    $ticket = $request($viewer);
    $f->check($take($viewer,$ticket)===null,'Not ready yet');
    $f->check($request($viewer)===$ticket,'A lost response asks again for the same picture');
    // The same person, another window: it waits for its turn and the first picture is kept.
    $f->sql('UPDATE terminal_image SET viewer_id=? WHERE ticket=?',[$other,$ticket]);
    $refuse(fn () => $request($viewer),429);
    $f->check($f->sql('SELECT ticket FROM terminal_image WHERE contact_id=?',[$contact])->fetchColumn()===$ticket,'The picture in progress is kept');
    $f->sql('UPDATE terminal_image SET viewer_id=? WHERE ticket=?',[$viewer,$ticket]);
    $refuse(fn () => $take($other,$ticket));
    $remove = fn () => $f->sql("DELETE FROM allowed_operation WHERE context_id=? AND operation='sessions.configure'",[$viewer]);
    $remove();
    $f->check($poll()===null,'Lost access before capture');
    $grant('phone',Operation::Configure);
    $refuse(fn () => $take($viewer,$ticket));
    $ticket = $request($viewer);
    $f->check($poll()===$ticket && $poll()===null,'Only one host claim');
    $lost=$ticket;
    $f->sql("UPDATE terminal_image SET deadline=now()-interval '1 second' WHERE ticket=?",[$lost]);
    $refuse(fn () => $take($viewer,$lost));
    $ticket=$request($viewer);
    $f->check($lost!==$ticket && $poll()===$ticket,'Fresh ticket after expiry of a claimed capture');
    $upload = fn ($data) => $store->transaction(fn () => $relay->upload($access->current($host['id']),$ticket,$data));
    $refuse(fn () => $upload('Not an image'),400);
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGNgYGAAAAAEAAH2FzhVAAAAAElFTkSuQmCC');
    $upload($png);
    $refuse(fn () => $upload($png));
    $remove();
    $refuse(fn () => $take($viewer,$ticket));
    $f->sql("UPDATE terminal_image SET deadline=now()-interval '1 second'");
    $grant('phone',Operation::Configure);
    $refuse(fn () => $take($viewer,$ticket));
    $relay->purge();
    $f->check(!$f->sql('SELECT 1 FROM terminal_image')->fetchColumn(),'Expired image purged');

    $poll();
    $http = new TerminalImages($store,$f,'web');
    $timed = fn (string $period) => $http->handle(Request::create($origin.'/app/terminal-image/'.$contact,'POST',
        server:['HTTP_ORIGIN'=>$origin,'HTTP_X_SOHUB_LIVE'=>'1','HTTP_AUTHORIZATION'=>'Bearer test-web-phone',
            'HTTP_X_SOHUB_VIEW'=>$viewer,'HTTP_X_SOHUB_CAPTURE_PERIOD'=>$period]));
    $f->check($timed('7')->getStatusCode()===400 && $timed('1.5')->getStatusCode()===400 && !$claim(),
        'An invalid cadence cannot issue a ticket');
    $key = json_decode($timed('10')->getContent(),true)['ticket'];
    $f->check(json_decode($timed('1')->getContent(),true)['ticket']===$key,'Keep a pending frame on period change');
    $f->sql("UPDATE terminal_image SET deadline=now()+interval '10 seconds' WHERE ticket=?",[$key]);
    $timing = $claim();
    $f->check($timing->ticket===$key && $timing->period===10 && $timing->remainingMs>0 && $timing->remainingMs<=10000
        && !$claim(), 'One timing window for the original ticket only');
    $store->transaction(fn()=>$relay->upload($access->current($host['id']),$key,$png));
    $f->check($take($viewer,$key)===$png, 'A paced frame uses the same upload and consumption rules');
    if (getenv('SOHUB_CAPTURE_COST')==='1') require __DIR__.'/capture-cost.php';
    $live = fn ($method,$id,$actor='phone') => $http->handle(Request::create($origin.'/app/terminal-image/'.$id,$method,
        server:['HTTP_ORIGIN'=>$origin,'HTTP_X_SOHUB_LIVE'=>'1','HTTP_AUTHORIZATION'=>'Bearer test-web-'.$actor,
            'HTTP_X_SOHUB_VIEW'=>$f->id($actor)]));
    $f->sql("UPDATE terminal_image SET announced_at=now()-interval '25 seconds'");
    $f->check($live('POST',$contact,'other')->getStatusCode()===404,'Missing heartbeat never reveals foreign access');
    $f->check($live('POST',$contact)->getStatusCode()===503,'Only owner can retry missing heartbeat');
    $f->check($poll()===null,'Reappearing renderer has no pending capture');
    $budget = $f->id('live.viewer.budget');
    $f->sql("INSERT INTO request_budget(id,capacity,window_seconds,used,resets_at)
        VALUES (?,12,60,6,now()+interval '60 seconds')",[$budget]);
    $f->sql('UPDATE access_context SET budget_id=? WHERE id=?',[$budget,$viewer]);
    // A single viewer backs off at a quarter of capacity, before the half-full reserve.
    foreach ([1=>1, 2=>3, 5=>6] as $used=>$seconds) {
        $f->sql('UPDATE request_budget SET used=? WHERE id=?',[$used,$budget]);
        $f->check($access->admitLive($viewer,true)===$seconds,'Live viewer delay matches its actual admission band');
    }
    $f->check($live('POST',$contact,'other')->getStatusCode()===404,'Live hint cannot grant a session');
    $response = $live('POST',$contact);
    $ticket = json_decode($response->getContent(),true)['ticket'];
    $f->check($response->getStatusCode()===202 && $response->headers->get('SoHub-Idle-Seconds')==='6'
        && $poll()===$ticket,'Live reader shares the idle delay and host claim');
    $pending = $live('GET',$ticket);
    $f->check($pending->getStatusCode()===202 && $pending->headers->get('Retry-After')==='6','Slow down a pending frame');
    $store->transaction(fn()=>$relay->upload($access->current($host['id']),$ticket,$png));
    $f->check($live('GET',$ticket,'other')->getStatusCode()===404,'No other reader can consume a live frame');
    $result = $live('GET',$ticket);
    $f->check($result->getContent()===$png && $result->headers->hasCacheControlDirective('no-store')
        && $live('GET',$ticket)->getStatusCode()===404,'Live frame is non-cacheable and single-use');
    $f->check($live('POST',$contact)->getStatusCode()===429 && $live('GET',$ticket)->getStatusCode()===429,
        'Live starts and reads yield before the shared limit');
    $f->check($f->sql('SELECT used FROM request_budget WHERE id=?',[$budget])->fetchColumn()===10,
        'Both refusals leave the remaining capacity intact');
    $f->sql("UPDATE request_budget SET capacity=180,used=125 WHERE id=?",[$budget]);
    $response = $live('POST',$contact);
    $f->check($response->getStatusCode()===202 && $response->headers->get('SoHub-Idle-Seconds')==='6',
        'Last live start is admitted slowly');
    $ticket = json_decode($response->getContent(),true)['ticket'];
    $refusal = $live('POST',$contact);
    $retry = (int)$refusal->headers->get('Retry-After');
    $f->check($refusal->getStatusCode()===429 && $retry>0 && $retry<=60 && $poll()===$ticket,
        'No further refresh before the reset, issued ticket still available');
    $f->sql("UPDATE request_budget SET used=161 WHERE id=?",[$budget]);
    $store->transaction(fn()=>$relay->upload($access->current($host['id']),$ticket,$png));
    $f->check($live('GET',$ticket)->getContent()===$png && $live('GET',$ticket)->getStatusCode()===429,
        'Finish an issued picture through 162 of 180');
    $f->sql("UPDATE request_budget SET resets_at=now()-interval '1 second' WHERE id=?",[$budget]);
    $f->check($live('POST',$contact)->getStatusCode()===202 &&
        $f->sql('SELECT used FROM request_budget WHERE id=?',[$budget])->fetchColumn()===1,
        'Live playback can resume in the next window');
    $f->sql("UPDATE terminal_image SET deadline=now()-interval '1 second' WHERE contact_id=?",[$contact]);
    $f->sql('UPDATE access_context SET budget_id=NULL WHERE id=?',[$viewer]);
    $f->sql('DELETE FROM request_budget WHERE id=?',[$budget]);

    $observe = function(string $state, int $age) use ($f,$contact,$instance) {
        $f->sql("INSERT INTO session_activity(contact_id,instance_id,request_id,state,client,observed_at)
            VALUES(?,?,gen_random_uuid(),?,'codex',now()-?::integer*interval '1 second')
            ON CONFLICT(contact_id) DO UPDATE SET state=excluded.state, observed_at=excluded.observed_at",
            [$contact,$instance,$state,$age]);
    };
    $hint=fn()=>\Sowapps\SoHub\Infrastructure\SessionActivity::describe($store,$contact,false)['activity']['capture_hint'] ?? null;
    $auto=fn($id,$episode)=>$store->transaction(fn()=>$relay->request($access->current($id),$contact,$episode));
    $poll();
    $observe('unknown',14);
    $f->check(!$hint(),'One unknown observation is insufficient');
    $observe('unknown',8);
    $episode=$hint();
    $f->check((bool)$episode,'Persistent live uncertainty');
    $refuse(fn()=>$auto($other,$episode));
    $ticket=$auto($viewer,$episode);
    $refuse(fn()=>$auto($viewer,$episode));
    $f->check(!$hint() && $poll()==='auto/'.$ticket && $poll()===null,'Two windows share at most one automatic capture');
    $store->transaction(fn()=>$relay->upload($access->current($host['id']),$ticket,$png));
    $f->check($take($viewer,$ticket)===$png,'Automatic transfer still requires the owning viewer');
    $refuse(fn()=>$auto($viewer,$episode));
    $observe('idle',7);
    $observe('unknown',6);
    $observe('unknown',0);
    $f->check(!$hint(),'A one second state change never re-arms capture');
    // Simulate fresh observations after an outage, followed by stable recovery.
    $observe('unknown',32);
    $observe('unknown',12);
    $observe('unknown',5);
    $f->check(!$hint(),'Reconnection does not re-arm');
    $observe('paused',15);
    $observe('paused',7);
    $observe('unknown',6);
    $observe('unknown',0);
    $f->check(!$hint(),'Copy mode does not re-arm');
    $observe('idle',15);
    $observe('working',7);
    $observe('unknown',6);
    $observe('unknown',0);
    $new=$hint();
    $f->check($new && $new!==$episode,'Stable known observations re-arm a different episode');
    $refuse(fn()=>$auto($viewer,$episode));
    $auto($viewer,$new);
    $observe('permission',0);
    $f->check(!$poll(),'A recognized permission before claim suppresses automatic capture');
    $observe('unknown',0);
    $f->check(!$poll(),'A new unknown observation cannot reuse a ticket immediately');
    $f->sql("UPDATE terminal_image SET deadline=now()-interval '1 second'");
    $relay->purge();
    $f->sql('DELETE FROM session_activity WHERE contact_id=?',[$contact]);
    require __DIR__.'/saved-captures.php';
    $remove();
    $f->sql("DELETE FROM allowed_operation WHERE context_id=? AND operation='sessions.configure'",[$other]);
    echo "Terminal image isolation, revocation before claim and read, expiry and purge passed.\n";
})();
