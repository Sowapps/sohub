<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Http\TerminalControls;
use Sowapps\SoHub\Infrastructure\{Database, TerminalCancel};
use Sowapps\SoHub\Protocol\Operation;
use Symfony\Component\HttpFoundation\Request;

// The original phone message is waiting, before any dispatch or delivery receipt.
(function () use ($f, $db, $host, $active, $message, $identity, $grant): void {
    $relay = new TerminalCancel(new Database($db));
    $endpoint = new TerminalControls($f->registry, $identity, 'api', $relay);
    $viewer = $f->id('phone');
    $contact = $active['contact_point_id'];
    $delivery = $message['deliveries'][0]['id'];
    $link = $f->id('auto-link');
    $poll = fn ($key) => $relay->poll($host['id'], $contact, $f->id('live.run'), $key, 'claude', true);
    $configure = fn ($enabled) => $relay->configure($viewer, $contact, $relay->inspect($viewer, $contact)['live'], $enabled);
    $confirm = function ($key, $expected) use ($f, $endpoint, $host, $delivery) {
        $response = $endpoint->handle(Request::create('/api/v1/terminal-cancel/automatic/'.$delivery, 'POST', server: [
            'HTTP_AUTHORIZATION'=>'Bearer '.$host['credential'], 'CONTENT_TYPE'=>'application/json',
        ], content: json_encode(['link'=>$key])));
        $f->check($response->getStatusCode() === $expected, 'Automatic grant expected '.$expected.', got '.$response->getStatusCode());
    };
    $grant('phone', Operation::Configure);
    $poll($link);
    $confirm($link, 404);
    $configure(true);
    $f->check($poll($link) === 'auto', 'Automatic candidate');
    $configure(false);
    $confirm($link, 404);
    $configure(true);
    $live = $relay->inspect($viewer, $contact)['live'];
    $settings = $relay->preferences($viewer, $contact);
    $f->check(!isset($settings['live']) && $settings['automatic'], 'Details do not replace a pending challenge');
    $ticket = $relay->request($viewer, $contact, $live);
    $confirm($link, 404);
    $f->check($poll($link) === $ticket, 'Manual request wins a race with automatic dismissal');
    $relay->report($host['id'], $ticket, $link, 'failed');
    $f->sql('UPDATE terminal_cancel SET next_press=NULL WHERE contact_id=?', [$contact]);
    $poll($link);
    $confirm($link, 200);
    $f->sql('UPDATE terminal_cancel SET next_press=NULL WHERE contact_id=?', [$contact]);
    $f->sql("UPDATE terminal_cancel SET announced_at=now()-interval '2 minutes' WHERE contact_id=?", [$contact]);
    $relay->purge();
    $replacement = $f->id('auto-replacement');
    $poll($replacement);
    $confirm($link, 404);
    $confirm($replacement, 404);
    $configure(false);
    $f->sql("DELETE FROM allowed_operation WHERE context_id=? AND operation='sessions.configure'", [$viewer]);
    echo "Pending phone delivery, manual race, opt-out and replacement refusal passed.\n";
})();
