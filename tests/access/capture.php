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
    $remove();
    $f->sql("DELETE FROM allowed_operation WHERE context_id=? AND operation='sessions.configure'",[$other]);
    echo "Terminal image isolation, revocation before claim and read, expiry and purge passed.\n";
})();
