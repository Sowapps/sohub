<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

// Runs after choice.php. Filing and closing are independent, and a new connection continues its thread.
use Sowapps\SoHub\Infrastructure\SessionWindow;
use Sowapps\SoHub\Protocol\{Fault, Operation};

$owner = $issued['viewer'];
$own = $choices->run('SELECT actor_id, organization_id FROM access_context WHERE id = ?', [$owner])->fetch(PDO::FETCH_ASSOC);
$threadOf = hash('sha256', 'filing thread');
$filing = $call(Operation::Register, ['sharing' => true, 'thread_key' => $threadOf, 'instance' => $f->id('filing.run')] + $registration,
    bearer: $otherHost['credential'])['contact_point_id'];
$choices->run('UPDATE contact_point SET name = ? WHERE id = ?', ['Filing desk', $filing]);
$status = static function (string $viewer, string $contact, string $action) use ($f): int {
    try {
        $f->registry->session($viewer, $contact, $action);
    } catch (Fault $fault) {
        return $fault->status;
    }
    return 204;
};
$list = static fn (?bool $filed) => array_column($f->registry->call($owner, Operation::Contacts,
    (object) (['sessions' => 'continuous', 'limit' => 100] + ($filed === null ? [] : ['filed' => $filed])), true)->result['items'], null, 'id');

$f->check(isset($list(false)[$filing]) && !isset($list(true)[$filing]) && !isset($list(null)[$filing]['filed']), 'A new session is active');
$f->check(in_array($status($f->id('other'), $filing, 'file'), [403, 404], true) && !isset($list(true)[$filing]), 'Another person cannot file it');
$f->check($status($owner, $filing, 'file') === 204 && $status($owner, $filing, 'file') === 204, 'Filing twice is one filing');
$f->check(!isset($list(false)[$filing]) && $list(true)[$filing]['filed'] === true && !isset($list(true)[$filing]['archived_at']),
    'A filed session is listed apart and stays open');
$f->check($status($owner, $filing, 'erase') === 400, 'An unknown action is refused');
// Through HTTP, where a filter is only text.
$call(Operation::Contacts, ['sessions' => 'continuous', 'filed' => 'true']);
$call(Operation::Contacts, ['sessions' => 'continuous', 'filed' => 'false']);
$call(Operation::Contacts, ['sessions' => 'continuous', 'filed' => 'maybe'], 400);
$call(Operation::Contacts, ['filed' => 'true'], 400);
$live = static fn () => (bool) $choices->run('SELECT 1 FROM host_binding WHERE target_id = ? AND revoked_at IS NULL', [$filing])->fetchColumn();
$f->check($live(), 'Filing keeps the connection');
$bound = fn (string $actor, string $org) => SessionWindow::bound($choices, $actor, $org, $filing, $threadOf);
$f->check($bound($own['actor_id'], $own['organization_id'])
    && !$bound($f->id('other'), $own['organization_id'])
    && !$bound($own['actor_id'], $f->id('other'))
    && isset($list(true)[$filing]), 'Reload checks the live owner and organization without unfiling');
$resume = fn (string $actor, string $thread) => SessionWindow::resume($choices, $actor, $own['organization_id'], $filing, $thread);
$f->check(!$resume($f->id('other'), $threadOf) && !$resume($own['actor_id'], hash('sha256','another thread'))
    && isset($list(true)[$filing]), 'No other operator or wrong thread can restore this session');
$f->check($resume($own['actor_id'], $threadOf) && $resume($own['actor_id'], $threadOf)
    && isset($list(false)[$filing]), 'Explicit local resume restores only this live thread once');
$f->check($status($owner, $filing, 'file') === 204, 'The same conversation can be filed again');
$f->check(SessionWindow::previous($choices, $own['actor_id'], $own['organization_id'], 'Filing desk', $threadOf) === null, 'A live session is not resumed');

$f->check(in_array($status($f->id('other'), $filing, 'close'), [403, 404], true) && $live(), 'Another person cannot close it');
$f->check($status($owner, $filing, 'close') === 204 && !$live(), 'Closing ends the connection');
$f->check(!$resume($own['actor_id'], $threadOf), 'Explicit local resume cannot revive a closed connection');
$f->check($status($owner, $filing, 'close') === 204, 'Closing twice is one closing');
$f->check(isset($list(true)[$filing]['archived_at'], $list(true)[$filing]['filed']), 'A session can be filed and closed');
$f->check($status($owner, $filing, 'unfile') === 204 && isset($list(false)[$filing]['archived_at']) && !isset($list(true)[$filing]),
    'A closed session can return to the active list');
try {
    $f->registry->call($owner, Operation::Send, (object) ['request_id' => $f->id('closed.send'), 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 60),
        'input' => (object) ['target' => (object) ['kind' => 'contact_point', 'id' => $filing], 'content' => (object) ['type' => 'text', 'version' => 1, 'text' => 'Too late']]]);
    throw new RuntimeException('Sent to a closed session');
} catch (Fault $fault) {
    $f->check(in_array($fault->status, [403, 404, 409], true), 'A closed session receives nothing');
}

$pair = SessionWindow::previous($choices, $own['actor_id'], $own['organization_id'], 'Filing desk', $threadOf);
$f->check($pair === [$filing, $f->id('filing.run')], 'A new offer finds the closed connection of the same conversation');
$f->check(SessionWindow::previous($choices, $own['actor_id'], $own['organization_id'], 'Another name', $threadOf) === null
    && SessionWindow::previous($choices, $own['actor_id'], $own['organization_id'], 'Filing desk', hash('sha256', 'other')) === null,
    'Another name or conversation continues nothing');
$prior = SessionWindow::renewal($choices, $own['actor_id'], $own['organization_id'], 'Filing desk', ...$pair);
$f->check($prior['contact'] === $filing && $prior['device_id'] !== null, 'The new connection keeps the same host device, hence the same thread');

// A relay that died without closing leaves its session open. The next offer of the conversation ends it.
$lostThread = hash('sha256', 'lost thread');
$lost = $call(Operation::Register, ['sharing' => true, 'thread_key' => $lostThread, 'instance' => $f->id('lost.run')] + $registration,
    bearer: $otherHost['credential'])['contact_point_id'];
$choices->run('UPDATE contact_point SET name = ? WHERE id = ?', ['Filing desk', $lost]);
$bound = static fn () => (bool) $choices->run('SELECT 1 FROM host_binding WHERE target_id = ? AND revoked_at IS NULL', [$lost])->fetchColumn();
$seen = static fn (int $seconds) => $choices->run("INSERT INTO session_activity (contact_id, instance_id, request_id, state, client, observed_at)
    VALUES (?, ?, ?, 'idle', 'claude', clock_timestamp() - make_interval(secs => ?)) ON CONFLICT (contact_id) DO UPDATE SET observed_at = excluded.observed_at",
    [$lost, $f->id('lost.run'), $f->id('lost.seen'), $seconds]);
$end = static fn (string $name, string $thread) => SessionWindow::abandoned($choices, $own['actor_id'], $own['organization_id'], $name, $thread);
$seen(5);
$f->check($end('Filing desk', $lostThread) && $bound(), 'A reporting session is never ended by an offer');
$seen(90);
$f->check(!$end('Another name', $lostThread) && !$end('Filing desk', hash('sha256', 'other')) && $bound(),
    'Another name or conversation ends nothing');
$f->check(!$end('Filing desk', $lostThread) && !$bound(), 'A silent session of the same conversation is ended');
$f->check(SessionWindow::previous($choices, $own['actor_id'], $own['organization_id'], 'Filing desk', $lostThread) === [$lost, $f->id('lost.run')],
    'The next offer continues it instead of standing beside it');

// A session lost long ago never takes the place of the one closed since.
$old = $call(Operation::Register, ['sharing' => true, 'thread_key' => $threadOf, 'instance' => $f->id('old.run')] + $registration,
    bearer: $otherHost['credential'])['contact_point_id'];
$choices->run('UPDATE contact_point SET name = ? WHERE id = ?', ['Filing desk', $old]);
$choices->run("INSERT INTO session_activity (contact_id, instance_id, request_id, state, client, observed_at)
    VALUES (?, ?, ?, 'idle', 'claude', clock_timestamp() - interval '1 hour')", [$old, $f->id('old.run'), $f->id('old.seen')]);
$f->check(!$end('Filing desk', $threadOf) && !$choices->run('SELECT 1 FROM host_binding WHERE target_id = ? AND revoked_at IS NULL', [$old])->fetchColumn()
    && SessionWindow::previous($choices, $own['actor_id'], $own['organization_id'], 'Filing desk', $threadOf)[0] === $filing,
    'The connection closed since is continued');

// The new connection of a conversation ends the silent earlier one by itself, never a reporting or a later one.
$pairThread = hash('sha256', 'pair thread');
$pair = [];
foreach (['before', 'after'] as $name) {
    $pair[$name] = $call(Operation::Register, ['sharing' => true, 'thread_key' => $pairThread, 'instance' => $f->id('pair.'.$name)] + $registration,
        bearer: $otherHost['credential'])['contact_point_id'];
    $choices->run("INSERT INTO session_activity (contact_id, instance_id, request_id, state, client, observed_at)
        VALUES (?, ?, ?, 'idle', 'claude', clock_timestamp())", [$pair[$name], $f->id('pair.'.$name), $f->id('pair.seen.'.$name)]);
}
$open = static fn (string $name) => !$choices->run('SELECT ended_at FROM contact_point WHERE id = ?', [$pair[$name]])->fetchColumn();
$silent = static fn (string $name, int $seconds) => $choices->run('UPDATE session_activity SET observed_at = clock_timestamp() - make_interval(secs => ?)
    WHERE contact_id = ?', [$seconds, $pair[$name]]);
SessionWindow::succeeded($choices, $pair['after']);
$f->check($open('before') && $open('after'), 'Two reporting sessions stay');
$silent('after', 300);
SessionWindow::succeeded($choices, $pair['before']);
$f->check($open('after'), 'An earlier session never ends a later one');
$silent('before', 300);
$report = $api->handle(Symfony\Component\HttpFoundation\Request::create(Operation::Activity->path(), 'POST',
    server: ['HTTP_AUTHORIZATION' => 'Bearer '.$otherHost['credential'], 'CONTENT_TYPE' => 'application/json'],
    content: json_encode(['request_id' => $f->id('pair.report'), 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 5),
        'input' => ['contact_point_id' => $pair['after'], 'instance' => $f->id('pair.after'), 'state' => 'idle', 'client' => 'claude',
            'observed_at' => gmdate('Y-m-d\TH:i:s\Z')]])));
$f->check($report->getStatusCode() === 200, 'Report accepted');
$f->check(!$open('before') && $open('after') && isset($list(false)[$pair['after']]) && !isset($list(false)[$pair['before']]),
    'One report leaves a single row for the conversation');

// Asking to open a closed session again reaches the host once, for its owner only, and grants nothing by itself.
$place = sys_get_temp_dir().'/sohub-ask-'.bin2hex(random_bytes(6));
mkdir($place, 0700);
putenv('SOHUB_ENROLLMENT_DIR='.$place);
$asked = static fn () => Sowapps\SoHub\Infrastructure\LocalEnrollment::asked();
$f->sql('INSERT INTO organization_administrator (organization_id, actor_id) VALUES (?, ?) ON CONFLICT DO NOTHING', [$own['organization_id'], $own['actor_id']]);
$f->check(in_array($status($f->id('other'), $filing, 'reopen'), [403, 404], true) && !$asked(), 'Another person cannot ask');
$f->check($status($owner, $pair['after'], 'reopen') === 204 && !$asked(), 'An open session needs nothing');
$f->check($status($owner, $filing, 'reopen') === 204 && $asked() === [$threadOf] && !$asked(), 'The host reads the request once');
$f->check($status($owner, $filing, 'reopen') === 204 && touch(glob($place.'/*')[0], time() - 120) && !$asked() && !glob($place.'/*'),
    'An old request is dropped');
$f->check((bool) $choices->run('SELECT ended_at FROM contact_point WHERE id = ?', [$filing])->fetchColumn(), 'Asking opens nothing by itself');
putenv('SOHUB_ENROLLMENT_DIR');
rmdir($place);

// Only a new approval from the phone brings a filed conversation back. A technical restart keeps it filed.
$resumed = static fn (string $run, string $key) => $call(Operation::Register, ['name' => 'Filing desk', 'sharing' => true,
    'thread_key' => $threadOf, 'instance' => $f->id($run)] + $registration, bearer: $key)['contact_point_id'];
$approve = static fn (string $request) => $f->registry->call($owner, Operation::Enroll, (object) ['request_id' => $f->id($request),
    'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 60), 'input' => (object) ['device_id' => $prior['device_id'],
        'resume_contact' => $filing, 'name' => 'Filing desk', 'valid_until' => $registration['valid_until']]])->result;
$status($owner, $filing, 'file');
$restarted = $resumed('restart.run', $otherHost['credential']);
$f->check(isset($list(true)[$restarted]) && !isset($list(false)[$restarted]), 'A restarted host keeps the conversation filed');
$status($owner, $restarted, 'close');

$approved = $approve('filing.resume');
$f->check(isset($list(true)[$restarted]), 'Nothing moves before the resumed session is connected');
$f->registry->chooseSharing($owner, $approved['id'], 'continuous', $filing);
$back = $resumed('resume.run', $approved['credential']);
$f->check(isset($list(false)[$back]) && !isset($list(true)[$back]), 'The approved session returns to Messages');
$f->check($policyOf($back) === ['continuous', 'progress']
    && $choices->run('SELECT catch_up FROM session_sharing WHERE contact_id = ?', [$back])->fetchColumn() === 5,
    'The resumed session asks for five recent messages');

$status($owner, $back, 'file');
$again = $resumed('resume.restart', $approved['credential']);
$f->check(isset($list(true)[$again]) && !isset($list(false)[$again]), 'The same approval never restores twice');

$status($owner, $back, 'unfile');
$late = $approve('filing.late');
$status($owner, $back, 'file');
$after = $resumed('late.run', $late['credential']);
$f->check(isset($list(true)[$after]) && !isset($list(false)[$after]), 'A filing made after the approval stays');
