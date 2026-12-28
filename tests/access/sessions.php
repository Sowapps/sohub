<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Protocol\Operation;
use Symfony\Component\HttpFoundation\Request;

$registration = ['name' => 'Same name', 'valid_until' => $until, 'instance' => $f->id('first.run')];
$call(Operation::Register, $registration, 404);
$call(Operation::Register, ['valid_until' => gmdate('Y-m-d\TH:i:s\Z', time() + 7200)] + $registration, 403, bearer: $key);
$first = $call(Operation::Register, $registration, bearer: $key, request: $f->id('register'));
$retry = $call(Operation::Register, $registration, bearer: $key, request: $f->id('register'));
$f->check(!isset($retry['credential']) && $retry['id'] === $first['id'], 'Registration replay');
$call(Operation::Register, $registration, 409, bearer: $key);
$sessionRequest = Request::create('/', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$first['credential']]);
$f->check($identity->authenticate($sessionRequest, 'mcp') === $first['id']
    && $f->registry->visible($first['id']) === [Operation::Send, Operation::Peers, Operation::PeerSend, Operation::Resolve,
        Operation::Declare, Operation::Tasks, Operation::UpdateTask, Operation::Reactions, Operation::React],
    'Session may send, use its allowed dialogues, close its own forms and offer its own actions');
$next = $call(Operation::Register, ['instance' => $f->id('second.run')] + $registration, bearer: $key);
$contacts = fn () => array_column($call(Operation::Contacts, [])['items'], 'id');
$one = $first['contact_point_id'];
$two = $next['contact_point_id'];
$f->check($one !== $two && !array_diff([$one, $two], $contacts()), 'Same name, different contacts');
$end = ['instance' => $registration['instance'], 'contact_point_id' => $one];
$call(Operation::End, ['contact_point_id' => $two] + $end, 404, bearer: $key);
$otherHost = $call(Operation::Enroll, $enroll);
$call(Operation::End, $end, 404, bearer: $otherHost['credential']);
$call(Operation::End, $end, bearer: $key);
$f->check(!$identity->authenticate($sessionRequest, 'mcp') && !in_array($one, $contacts(), true)
    && in_array($two, $contacts(), true), 'End only the original session');
$call(Operation::Register, $registration, 409, bearer: $key);
$f->sql("UPDATE access_context SET expires_at = now() - interval '1 minute' WHERE id = ?", [$next['id']]);
$f->check(!in_array($two, $contacts(), true), 'Expired session hidden');
