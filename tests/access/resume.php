<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Link\HttpsEndpoint;
use Sowapps\SoHub\Protocol\Operation;

(function () use ($f, $poll, $request, $ask, $contact, $link, $cool, $call, $remove, $grant): void {
    $next = fn () => $poll(resume: true);
    $intent = fn () => ['action'=>'resume', 'live'=>$request($contact)['live']];
    $offered = function () use ($call, $contact) {
        $rows = array_column($call(Operation::Contacts, ['sessions'=>'retained'])['items'], null, 'id');
        return in_array('terminal.resume.v1', $rows[$contact]['capabilities'], true);
    };
    $poll();
    $f->check(!$offered() && !$request($contact)['resume_supported'], 'Legacy connector excludes resume');
    $old = $intent();
    $request($contact, $old, 404);
    $f->check(!$next() && $offered() && $request('preferences/'.$contact)['resume_supported'], 'Live capability');
    $request($contact, $old, 404);
    $resume = $intent();
    $request($contact, $resume + ['key'=>'Escape'], 400);
    $request($contact, $resume, 404, 'other');
    $ticket = $request($contact, $resume, 202)['ticket'];
    $request($contact, $resume, 404);
    $cool();
    $request($contact, $ask(), 429);
    $header = $next();
    $f->check($header === "$link/resume/$ticket" && !$next()
        && $request('result/'.$ticket)['state'] === 'pending', 'Single typed claim');
    $request($contact, $intent(), 429);
    $wire = 'SoHub-Cancel: '.$header;
    $f->check(HttpsEndpoint::cancelHeader([$wire]) === ['link'=>$link,'action'=>'resume','ticket'=>$ticket]
        && HttpsEndpoint::cancelHeader(["SoHub-Cancel: $link/$ticket"])['action'] === 'cancel'
        && HttpsEndpoint::cancelHeader(["SoHub-Cancel: $link/auto"])['action'] === 'auto', 'Separate actions');
    $f->check(!HttpsEndpoint::cancelHeader([$wire, "SoHub-Cancel: $link/$ticket"])
        && !HttpsEndpoint::cancelHeader(["SoHub-Cancel: $link/resume/auto"])
        && !HttpsEndpoint::cancelHeader(["SoHub-Cancel: $link/restore/$ticket"]), 'Reject ambiguous instructions');
    $proof = ['link'=>$link,'state'=>'resumed'];
    $request($ticket, ['state'=>'sent'] + $proof, 404, 'host');
    $request($ticket, ['state'=>'dismissed'] + $proof, 404, 'host');
    $request($ticket, $proof, 200, 'host');
    $request($ticket, $proof, 404, 'host');
    $f->check($request('result/'.$ticket)['state'] === 'resumed', 'Confirmed resume');
    $request($contact, $ask(), 429);
    $cool();
    $ticket = $request($contact, $intent(), 202)['ticket'];
    $f->check(!$poll() && !$next() && $request('result/'.$ticket)['state'] === 'failed',
        'Capability withdrawal fails the ticket without a fallback press');
    $cool();
    $ticket = $request($contact, $intent(), 202)['ticket'];
    $remove();
    $f->check(!$next(), 'Check authorization before resuming');
    $grant('phone', Operation::Configure);
    $f->check(!$next() && $request('result/'.$ticket)['state'] === 'failed', 'Lost grant prevents replay');
    $cool();
    $ticket = $request($contact, $intent(), 202)['ticket'];
    $f->check($next() === "$link/resume/$ticket", 'Claim before lost evidence');
    $f->sql("UPDATE terminal_cancel SET deadline=now()-interval '1 second' WHERE ticket=?", [$ticket]);
    $request($ticket, $proof, 404, 'host');
    $f->check(!$next() && $request('result/'.$ticket)['state'] === 'unknown', 'No invented resume');
    $cool();
})();
