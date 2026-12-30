<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Application\{PermissionPrompt, PermissionRequests};
use Sowapps\SoHub\Http\TerminalControls;
use Sowapps\SoHub\Infrastructure\{Database, TerminalPermission};
use Sowapps\SoHub\Protocol\{Fault, Operation};
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Uid\Uuid;

(function () use ($f, $db, $host, $identity, $relay, $poll, $contact, &$link, $origin, $grant, $remove): void {
    $store = new TerminalPermission(new Database($db));
    $phone = new TerminalControls($f->registry, $f, 'web', $relay, permissions:$store);
    $driver = new TerminalControls($f->registry, $identity, 'api', $relay, permissions:$store);
    $send = function (string $path, array|string|null $data = null, int $status = 200, string $actor = 'phone',
        array $overrides = [], ?TerminalControls $port = null) use ($f, $host, $origin, $phone, $driver): array {
        $api = $actor === 'host';
        $base = $api ? '/api/v1/terminal-permission/' : '/app/terminal-permission/';
        $headers = ['HTTP_AUTHORIZATION'=>'Bearer '.($api ? $host['credential'] : 'test-web-'.$actor),
            'HTTP_X_SOHUB_VIEW'=>$f->id($actor), 'HTTP_ORIGIN'=>$origin, 'CONTENT_TYPE'=>'application/json'];
        $response = ($port ?? ($api ? $driver : $phone))->handle(Request::create($origin.$base.$path,
            $data === null ? 'GET' : 'POST', server:$overrides+$headers,
            content:is_array($data) ? json_encode($data, JSON_THROW_ON_ERROR) : $data));
        $f->check($response->getStatusCode() === $status && $response->headers->hasCacheControlDirective('no-store'),
            'Permission expected '.$status.', got '.$response->getStatusCode());
        if ($status >= 400) {
            $f->check($response->getContent() === '', 'No disclosure on refusal');
            return [];
        }
        return json_decode($response->getContent(), true, flags:JSON_THROW_ON_ERROR);
    };
    $simple = new class implements PermissionRequests {
        public function inspect(string $viewer, string $contact): ?array { return null; }
        public function choose(string $viewer, string $contact, string $prompt, int $choice): string { throw Fault::hidden(); }
        public function result(string $viewer, string $ticket): array { throw Fault::hidden(); }
        public function poll(string $host, string $contact, string $link, ?PermissionPrompt $prompt): ?array { return null; }
        public function report(string $host, string $ticket, string $link, string $state, ?string $observation = null): void
        {
            throw Fault::hidden();
        }
    };
    $substitute = new TerminalControls($f->registry, $f, 'web', $relay, permissions:$simple);
    $f->check($send($contact, port:$substitute) === ['prompt'=>null], 'Substitute has no prompt');
    $send($contact, ['prompt'=>$link, 'choice'=>1], 404, port:$substitute);
    $send($contact, status:400, port:new TerminalControls($f->registry, $f, 'web', $relay));

    $new = fn () => ['id'=>(string) Uuid::v4(), 'text'=>"Permission fixture\nRead private-sample.txt?",
        'choices'=>[['id'=>1,'label'=>'Once'], ['id'=>3,'label'=>'For this session'],
            ['id'=>7,'label'=>'Always for private-sample.txt'], ['id'=>9,'label'=>'Deny']]];
    $announce = function (?array $prompt, int $status = 200) use ($send, &$link, $contact) {
        return $send($contact, ['link'=>$link, 'prompt'=>$prompt], $status, 'host')['decision'] ?? null;
    };
    $read = fn () => $send($contact)['prompt'];
    $result = fn (string $ticket) => $send('result/'.$ticket)['state'];
    $report = function ($ticket, $state, $status = 200) use ($send, &$link) {
        return $send('result/'.$ticket, ['link'=>$link, 'state'=>$state], $status, 'host');
    };
    $start = function (array $prompt) use ($poll, $announce, $read, $send, $contact, $f) {
        $poll();
        $f->check($announce($prompt) === null, 'No automatic selection');
        $shown = $read();
        $f->check($shown && $shown['id'] !== $prompt['id'] && $shown === ['id'=>$shown['id']] + $prompt,
            'Opaque occurrence carries complete wording and offered choices');
        return ['prompt'=>$shown['id'], 'choice'=>7];
    };
    $submit = fn (array $prompt) => $send($contact, $start($prompt), 202)['ticket'];

    $poll();
    $p = $new();
    $send($contact, ['link'=>$link], 400, 'host');
    $send($contact, ['link'=>$f->id('wrong'), 'prompt'=>$p], 404, 'host');
    $send($contact, ['link'=>$link, 'prompt'=>$p], 403, 'host', ['HTTP_AUTHORIZATION'=>'Bearer invalid']);
    $send($contact, ['link'=>$link, 'prompt'=>$p], 400);
    $send($contact, status:400, actor:'host');
    $send($contact.'?preview=1', status:400);
    $send($contact, status:403, overrides:['HTTP_X_SOHUB_VIEW'=>$f->id('other')]);
    $send($contact, status:404, actor:'other');
    foreach ([['text'=>' '], ['text'=>"text\u{202e}"], ['text'=>str_repeat('x', 8193)], ['extra'=>true],
        ['choices'=>[]], ['choices'=>[$p['choices'][0]]], ['choices'=>array_fill(0, 2, $p['choices'][0])],
        ['choices'=>[['id'=>0,'label'=>'Yes'], $p['choices'][1]]],
        ['choices'=>[['id'=>1,'label'=>"y\nn"], $p['choices'][1]]],
        ['choices'=>[['id'=>1,'label'=>'Yes','key'=>'Enter'], $p['choices'][1]]]] as $bad) {
        $announce($bad+$p, 400);
    }
    $f->check($read() === null, 'Malformed observations do not create a request');
    $decision = $start($p);
    $send($contact, $decision, 404, 'other');
    $send($contact, $decision, 403, overrides:['HTTP_ORIGIN'=>'https://other.test']);
    $send($contact, $decision, 400, overrides:['CONTENT_TYPE'=>'text/plain']);
    $send($contact, $decision+['key'=>'Enter'], 400);
    $send($contact, '{"prompt":"'.$decision['prompt'].'","choice":1,"choice":7}', 400);
    foreach ([true,'7',0,10] as $choice) $send($contact, ['choice'=>$choice]+$decision, 400);
    $send($contact, ['choice'=>2]+$decision, 404);
    $send($contact, ['prompt'=>$p['id']]+$decision, 404);
    $issued = $send($contact, $decision, 202);
    $ticket = $issued['ticket'];
    $f->check($issued['state'] === 'pending' && $read() === null && $result($ticket) === 'pending',
        'One outstanding choice, no invented result');
    $send($contact, $decision, 404);
    $send('result/'.$ticket, status:404, actor:'other');
    $report($ticket, 'answered', 404);
    $f->check($announce($p) === ['ticket'=>$ticket,'prompt'=>$p['id'],'choice'=>7] && !$announce($p),
        'Return the exact non-contiguous choice once');
    $f->check($f->sql('SELECT content IS NULL AND choice IS NULL FROM terminal_permission WHERE ticket=?',
        [$ticket])->fetchColumn(), 'Claim wipes option and body');
    $send('result/'.$ticket, ['link'=>$f->id('wrong'), 'state'=>'answered'], 404, 'host');
    $report($ticket, 'approved', 400);
    $report($ticket, 'answered');
    $report($ticket, 'answered', 404);
    $announce(null);
    $f->check($result($ticket) === 'answered' && !$announce($p) && !$read(), 'Receipt survives clear without replay');
    $f->check(!$f->sql("SELECT 1 FROM audit_event WHERE metadata::text LIKE '%private-sample%'")->fetchColumn(),
        'Payload stays out of audit');

    $ticket = $submit($p = $new());
    $announce(['text'=>'A different command']+$p, 409);
    $f->check(!$announce($p,409) && !$read() && $result($ticket) === 'failed', 'Changed text invalidates the choice');
    $ticket = $submit($p = $new());
    $announce(['choices'=>array_reverse($p['choices'])]+$p, 409);
    $f->check($result($ticket) === 'failed', 'Reordered options invalidate a selection');
    foreach (['answered','failed','unknown'] as $state) {
        $ticket = $submit($p = $new());
        $f->check($announce($p)['ticket'] === $ticket, 'Claim for a state-only driver');
        $report($ticket, $state);
        $f->check($send('result/'.$ticket) === ['state'=>$state], 'Legacy receipt has exactly one field');
    }
    foreach (['different','identical','successor'] as $observation) {
        $ticket = $submit($p = $new());
        $path = 'result/'.$ticket;
        $receipt = ['state'=>'unknown', 'observation'=>$observation];
        $body = ['link'=>$link] + $receipt;
        $send($path, $body, 404, 'host');
        $f->check($announce($p)['ticket'] === $ticket, 'Claim before observation');
        $send($path, ['link'=>$f->id('wrong')] + $receipt, 404, 'host');
        foreach (['answered','failed','pending'] as $state) $send($path, ['state'=>$state]+$body, 400, 'host');
        foreach ([null, false, 1, [], 'Identical', 'successor ', 'Enter'] as $bad) {
            $send($path, ['observation'=>$bad]+$body, 400, 'host');
        }
        $send($path, ['key'=>'Enter']+$body, 400, 'host');
        $send($path, $body, actor:'host');
        $report($ticket, 'answered', 404);
        $send($path, status:404, actor:'other');
        $f->check($send($path) === $receipt, 'A menu observation preserves uncertainty for this viewer only');
        $f->check($f->sql('SELECT content IS NULL AND choice IS NULL FROM terminal_permission WHERE ticket=?',
            [$ticket])->fetchColumn(), 'No menu or choice retained with the receipt');
    }
    $f->sql("UPDATE terminal_permission SET deadline=now()-interval '61 seconds' WHERE ticket=?", [$ticket]);
    $send($path, status:404);
    $store->purge();
    $f->check(!$f->sql('SELECT 1 FROM terminal_permission WHERE ticket=?', [$ticket])->fetchColumn(),
        'The observation expires with its receipt');
    $old = $start($new());
    $announce($new());
    $send($contact, $old, 404);
    $ticket = $submit($new());
    $announce(null);
    $f->check(!$read() && $result($ticket) === 'failed', 'Local dismissal retires an unclaimed answer');
    $ticket = $submit($p = $new());
    $remove();
    $f->check(!$announce($p,409), 'Revoked before delivery');
    $grant('phone', Operation::Configure);
    $f->check(!$announce($p,409) && $result($ticket) === 'failed', 'Restored rights cannot replay a decision');
    $ticket = $submit($p = $new());
    $initial = $link;
    $link = (string) Uuid::v4();
    $poll();
    $link = $initial;
    $poll();
    $f->check(!$announce($p,409) && !$read(), 'No transfer on A to B to A link replacement');
    $send('result/'.$ticket, status:404);
    $old = $start($p = $new());
    $f->sql("UPDATE terminal_cancel SET announced_at=now()-interval '11 seconds' WHERE contact_id=?", [$contact]);
    $f->sql("UPDATE terminal_permission SET deadline=now()-interval '1 second' WHERE driver_id=?", [$p['id']]);
    $send($contact, $old, 404);
    $poll();
    $f->check(!$announce($p) && $read()['id'] !== $old['prompt'], 'Long pause renews the phone UUID for a live prompt');
    $send($contact, $old, 404);
    $retry = $send($contact, ['prompt'=>$read()['id'], 'choice'=>9], 202)['ticket'];
    $f->check($announce($p)['choice'] === 9, 'A fresh manual denial is possible after resync');
    $report($retry, 'answered');
    $ticket = $submit($p = $new());
    $f->sql('UPDATE terminal_permission SET deadline=now() WHERE ticket=?', [$ticket]);
    $f->check(!$announce($p) && $read() && $result($ticket) === 'failed', 'Expiry permits only a new decision');
    $ticket = $submit($p = $new());
    $f->check($announce($p)['ticket'] === $ticket, 'Fresh claim');
    $f->sql('UPDATE terminal_permission SET deadline=now() WHERE ticket=?', [$ticket]);
    $report($ticket, 'answered', 404);
    $f->check($result($ticket) === 'unknown', 'An uncertain effect cannot be answered twice');
    $f->sql("UPDATE terminal_permission SET deadline=now()-interval '61 seconds' WHERE ticket=?", [$ticket]);
    $store->purge();
    $f->check(!$announce($p) && !$read(), 'A live link still blocks the claimed prompt after receipt purge');
    $old = $start($new());
    $f->sql("UPDATE terminal_permission SET deadline=now() WHERE state='open'");
    $store->purge();
    $send($contact, $old, 404);
    $f->check(!$f->sql('SELECT 1 FROM terminal_permission WHERE content IS NOT NULL')->fetchColumn(), 'Expiry wipes content');
    $f->sql("UPDATE terminal_permission SET deadline=now()-interval '61 seconds'");
    $store->purge();
    $f->check(!$f->sql('SELECT 1 FROM terminal_permission')->fetchColumn(), 'Receipts purged');
    echo "Permission scope, claims, expiry, substituted port and stale decisions passed.\n";
})();
