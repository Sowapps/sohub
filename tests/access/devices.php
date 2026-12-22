<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Infrastructure\Database;
use Sowapps\SoHub\Infrastructure\McpSessions;
use Sowapps\SoHub\Protocol\Operation;

$remove = Operation::RemoveDevice;
$shared = ['device_id' => $f->id('shared')];
$call($remove, $shared, 403, revision: 1);
$grant('phone', $remove);
$grant('other', $remove);
$call($remove, $shared, 403, 'other', revision: 1);
$call($remove, ['device_id' => $f->id('private')], 404, revision: 1);
$call($remove, ['device_id' => $f->id('remote')], 404, revision: 1);
$call($remove, $shared, 400);
$call($remove, $shared, 409, revision: 2);
$sessions = new McpSessions(new Database($db));
$session = $sessions->open($active['id']);
$f->check($sessions->resume($active['id'], $session, true), 'Session open before withdrawal');
$removed = $call($remove, $shared, request: $f->id('removal'), revision: 1);
$f->check(!$removed['disconnected'] && !$sessions->resume($active['id'], $session, false), 'Close active session');
$f->check($call($remove, $shared, request: $f->id('removal'), revision: 1) === $removed, 'Withdrawal replay');
$call(Operation::Poll, [], 401, bearer: $key);
$tool($active['credential'], Operation::Send, $reply, 401);
$call(Operation::Register, $registration, 401, bearer: $key);
$call(Operation::Enroll, $enroll, 404);
$f->check(count($call(Operation::Devices, [])['items']) === 1, 'Independent device retained');
$self = $call($remove, ['device_id' => $f->id('mobile')], revision: 1);
$f->check($self['disconnected'], 'Current device withdrawn');
$call(Operation::Devices, [], 403);
