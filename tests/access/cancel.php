<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Http\{Api, TerminalControls};
use Sowapps\SoHub\Infrastructure\{Database, TerminalCancel, TerminalDraft};
use Sowapps\SoHub\Protocol\Operation;
use Symfony\Component\HttpFoundation\Request;

(function () use ($f, $db, $host, $contact, $grant, $identity, $call): void {
    $relay = new TerminalCancel(new Database($db));
    $drafts = new TerminalDraft(new Database($db));
    $web = new TerminalControls($f->registry, $f, 'web', $relay, $drafts);
    $report = new TerminalControls($f->registry, $identity, 'api', $relay, $drafts);
    $api = new Api($f->registry, $identity, cancels: $relay, drafts: $drafts);
    $viewer = $f->id('phone');
    $instance = $f->id('live.run');
    $link = $f->id('link');
    $origin = 'https://hub.test';
    $request = function (string $path, ?array $input = null, int $status = 200, string $actor = 'phone',
        array $overrides = [], bool $draft = false) use ($web, $report, $host, $origin, $f): array {
        $system = $actor === 'host';
        $base = $system ? '/api/v1/terminal-cancel/' : '/app/terminal-cancel/';
        if ($draft) $base = str_replace("cancel", "draft", $base);
        $headers = ['HTTP_AUTHORIZATION'=>'Bearer '.($system ? $host['credential'] : 'test-web-'.$actor),
            'HTTP_X_SOHUB_VIEW'=>$f->id($actor), 'HTTP_ORIGIN'=>$origin, 'CONTENT_TYPE'=>'application/json'];
        $response = ($system ? $report : $web)->handle(Request::create($origin.$base.$path, $input ? 'POST' : 'GET',
            server: $overrides+$headers, content: $input ? json_encode($input) : null));
        $f->check($response->getStatusCode() === $status,
            'Terminal control expected '.$status.', got '.$response->getStatusCode());
        return $status >= 400 ? [] : json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    };
    $poll = function (string $suffix = 'claude/1', ?string $run = null, bool $draft = false, bool $resume = false,
        ?string $sample = null)
        use ($api, $host, $instance, $contact, &$link, $f) {
        $response = $api->handle(Request::create(Operation::Poll->path(), server: [
            'HTTP_AUTHORIZATION'=>'Bearer '.$host['credential'],
            ...($resume ? ['HTTP_SOHUB_RESUME'=>'1'] : []),
            ...($sample!==null ? ['HTTP_SOHUB_CONTEXT'=>$sample] : []),
            'HTTP_SOHUB_DRAFT'=>$draft ? '1' : '0',
            'HTTP_SOHUB_CANCEL'=>$contact.'/'.($run ?? $instance).'/'.$link.'/'.$suffix,
        ]));
        $f->check($response->getStatusCode() === 200, 'Controls never interrupt polling');
        return $response->headers->get($draft ? 'SoHub-Draft' : 'SoHub-Cancel');
    };
    $cool = fn () => $f->sql("UPDATE terminal_cancel SET next_press=NULL WHERE contact_id=?", [$contact]);
    $ask = fn () => ['action'=>'cancel','live'=>$request($contact)['live']];
    $remove = fn () => $f->sql("DELETE FROM allowed_operation WHERE context_id=? AND operation='sessions.configure'", [$viewer]);

    $f->check($poll(run: $f->id('wrong.run')) === null, 'Refuse another instance');
    $request($contact, status: 404);
    $f->check($poll() === null, 'No unsolicited action');
    $request($contact, status: 404);
    $grant('phone', Operation::Configure);
    $grant('other', Operation::Configure);
    $request($contact, status: 404, actor: 'other');
    $request($contact, status: 403, overrides: ['HTTP_X_SOHUB_VIEW'=>$f->id('other')]);
    require __DIR__.'/permission.php';
    require __DIR__.'/draft.php';
    require __DIR__.'/resume.php';
    require __DIR__.'/compact.php';
    $poll();
    $rows = array_column($call(Operation::Contacts, ['sessions'=>'retained'])['items'], null, 'id');
    $f->check(in_array('terminal.cancel.v1', $rows[$contact]['capabilities'], true), 'Live web capability');
    $view = $request($contact);
    $f->check(!$view['automatic'] && $view['auto_supported'] && $view['client'] === 'claude', 'Automatic off');
    $config = ['live'=>$view['live'], 'action'=>'configure', 'automatic'=>true];
    $request($contact, $config, 403, overrides: ['HTTP_ORIGIN'=>'https://other.test']);
    $request($contact, ['automatic'=>1]+$config, 400);
    $f->check($request($contact, $config)['automatic'] && $poll() === $link.'/auto', 'Explicit preference');
    $f->check($poll('codex/0') === null && !$request($contact)['auto_supported'], 'Independent client');
    $request($contact, ['live'=>$request($contact)['live']]+$config, 404);
    $f->check($poll() === $link.'/auto', 'Original client preference');
    $f->check(!$request($contact, ['live'=>$request($contact)['live'], 'automatic'=>false]+$config)['automatic']
        && $poll() === null, 'Explicit opt out');

    $intent = $ask();
    $request($contact, $intent+['key'=>'Enter'], 400);
    $ticket = $request($contact, $intent, 202)['ticket'];
    $request($contact, $intent, 404);
    $request($contact, $ask(), 429);
    $request('result/'.$ticket, status: 404, actor: 'other');
    $f->check($request('result/'.$ticket)['state'] === 'pending' && $poll() === $link.'/'.$ticket
        && $poll() === null, 'Single claim, no replay');
    $proof = ['state'=>'sent','link'=>$link];
    $request($ticket, ['state'=>'approved']+$proof, 400, 'host');
    $request($ticket, ['state'=>'resumed']+$proof, 404, 'host');
    $request($ticket, ['link'=>$f->id('other')]+$proof, 404, 'host');
    $request($ticket, $proof, 200, 'host');
    $request($ticket, $proof, 404, 'host');
    $f->check($request('result/'.$ticket)['state'] === 'sent', 'No invented effect');
    $request($contact, $ask(), 429);
    $cool();
    $ticket = $request($contact, $ask(), 202)['ticket'];
    $remove();
    $f->check($poll() === null, 'Viewer revoked before claim');
    $grant('phone', Operation::Configure);
    $f->check($poll() === null && $request('result/'.$ticket)['state'] === 'failed', 'A restored grant cannot replay');
    $cool();
    $ticket = $request($contact, $ask(), 202)['ticket'];
    $link = $f->id('restart');
    $f->check($poll() === null && $request('result/'.$ticket)['state'] === 'failed', 'Reconnect invalidates a request');
    $cool();
    $ticket = $request($contact, $ask(), 202)['ticket'];
    $f->check($poll() === $link.'/'.$ticket, 'Fresh press');
    $f->sql("UPDATE terminal_cancel SET deadline=now()-interval '1 second' WHERE ticket=?", [$ticket]);
    $f->check($poll() === null && $request('result/'.$ticket)['state'] === 'unknown', 'Lost receipt');
    $cool();
    $ticket = $request($contact, $ask(), 202)['ticket'];
    $stale = $ask();
    $f->sql("UPDATE terminal_cancel SET announced_at=now()-interval '11 seconds' WHERE ticket=?", [$ticket]);
    $request($contact, status: 404);
    $f->check($poll() === null && $request('result/'.$ticket)['state'] === 'failed', 'Missed heartbeat');
    $request($contact, $stale, 404);
    $f->sql("UPDATE terminal_cancel SET announced_at=now()-interval '2 minutes' WHERE ticket=?", [$ticket]);
    $relay->purge();
    $f->check(!$f->sql('SELECT 1 FROM terminal_cancel WHERE ticket=?', [$ticket])->fetchColumn(), 'Stale rows purged');
    $remove();
    $f->sql("DELETE FROM allowed_operation WHERE context_id=? AND operation='sessions.configure'", [$f->id('other')]);
    echo "Cancellation authority, client preference, live link, expiry and receipts passed.\n";
})();
