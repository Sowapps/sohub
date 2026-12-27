<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Link\HttpsEndpoint;
use Sowapps\SoHub\Protocol\Operation;

(function () use ($f, $poll, $request, $contact, $drafts, $link, $call, $remove, $grant): void {
    $requestDraft = fn (...$args) => $request(...[...$args,'draft'=>true]);
    $next = fn () => $poll(draft: true);
    $read = ['action'=>'read'];
    $requestDraft($contact, $read, 404);
    $f->check($next()===null, 'Opening a session requests no text');
    $rows = array_column($call(Operation::Contacts, ['sessions'=>'retained'])['items'], null, 'id');
    $f->check(in_array('terminal.draft.v1',$rows[$contact]['capabilities'],true),'Live editor capability');
    $requestDraft($contact, $read, 404, 'other');
    $requestDraft($contact, $read, 403, overrides:['HTTP_X_SOHUB_VIEW'=>$f->id('other')]);
    $ticket = $requestDraft($contact, $read, 202)['ticket'];
    $header = "SoHub-Draft: $link/$ticket";
    $f->check(HttpsEndpoint::draftHeader([$header])===['link'=>$link,'ticket'=>$ticket,'preview'=>null], 'Read reaches host');
    $f->check(!HttpsEndpoint::draftHeader([$header,$header]),'Duplicate control refused');
    $requestDraft($contact, $read, 429);
    $f->check($next()==="$link/$ticket" && !$next(), 'Claim once');
    $ready = ['link'=>$link,'state'=>'ready','text'=>'x'];
    $requestDraft($ticket, ['link'=>$f->id('other')]+$ready, 404, 'host');
    $requestDraft($ticket, $ready, 200, 'host');
    $requestDraft($ticket, $ready, 404, 'host');
    $clear = ['action'=>'clear','preview'=>$ticket];
    $requestDraft($contact, $clear, 404);
    $requestDraft($ticket, status:404, actor:'other');
    $f->check($requestDraft($ticket)===['state'=>'ready','text'=>'x'],'Single-character preview');
    $requestDraft($ticket, status:404);
    $erase = $requestDraft($contact, $clear, 202)['ticket'];
    $f->check(HttpsEndpoint::draftHeader(["SoHub-Draft: $link/$erase/$ticket"])
        ===['link'=>$link,'ticket'=>$erase,'preview'=>$ticket], 'Clear reaches host');
    $requestDraft($contact, $clear, 404);
    $f->check($next()==="$link/$erase/$ticket", 'Bound clear');
    $requestDraft($erase, ['link'=>$link,'state'=>'cleared'], 200, 'host');
    $f->check($requestDraft($erase)['state']==='cleared', 'Clear result');
    $lost = $requestDraft($contact, $read, 202)['ticket'];
    $remove();
    $f->check(!$next(), 'Lost rights exclude read');
    $requestDraft($lost, status:404);
    $grant('phone', Operation::Configure);
    $f->check(!$next(),'Restoring rights does not resume a refused request');
    $lost = $requestDraft($contact, $read, 202)['ticket'];
    $f->sql("UPDATE terminal_draft SET deadline=now() WHERE ticket=?",[$lost]);
    $drafts->purge();
    $requestDraft($lost, status:404);
    $f->check(!$next(),'No delayed request after expiry');
})();
