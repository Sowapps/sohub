<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Infrastructure\{Database, CurrentAccess, TerminalImage};
use Sowapps\SoHub\Protocol\{Fault, Operation};

(function () use ($f,$db,$host,$contact,$grant): void {
    $store = new Database($db);
    $relay = new TerminalImage($store);
    $access = new CurrentAccess($store);
    $viewer = $f->id('phone');
    $other = $f->id('other');
    $instance = $f->id('live.run');
    $poll = fn () => $relay->poll($host['id'],$contact,$instance);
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
    $remove();
    $f->sql("DELETE FROM allowed_operation WHERE context_id=? AND operation='sessions.configure'",[$other]);
    echo "Terminal image isolation, revocation before claim and read, expiry and purge passed.\n";
})();
