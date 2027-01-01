<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Link\HttpsEndpoint;

(function () use ($f,$poll,$request,$contact,$link,$cool) {
    $next = fn ($sample) => $poll('codex/0',sample:$sample);
    $intent = fn () => ['action'=>'compact','live'=>$request($contact)['live']];
    $cool();
    $next('0/0');
    $f->check($request('preferences/'.$contact)['context_used']===0, 'Measured zero');
    $request($contact,$intent(),404);
    $next('101/1');
    $f->check(!isset($request($contact)['context_used']), 'Malformed measurement');
    $next('70/1');
    $ticket=$request($contact,$intent(),202)['ticket'];
    $f->check(!$next(null) && $request('result/'.$ticket)['state']==='failed','Capability withdrawn');
    $cool();
    $next('70/1');
    $ticket=$request($contact,$intent(),202)['ticket'];
    $header=$next('70/1');
    $f->check($header==="$link/compact/$ticket" && !$next('70/1')
        && HttpsEndpoint::cancelHeader(['SoHub-Cancel: '.$header])['action']==='compact','One typed claim');
    $request($ticket,['link'=>$link,'state'=>'sent'],404,'host');
    $request($ticket,['link'=>$link,'state'=>'compacted'],200,'host');
    $f->check($request('result/'.$ticket)['state']==='compacted','Native receipt');
    $cool();
})();
