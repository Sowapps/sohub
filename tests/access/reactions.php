<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Http\RecentWindow;
use Sowapps\SoHub\Protocol\{Operation, Fault};

// Second connection for the concurrent edit, always in a disposable schema.
if (realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    require dirname(__DIR__, 2).'/vendor/autoload.php';
    require dirname(__DIR__).'/Fixture.php';
    [$schema, $caller, $intent, $reason] = json_decode(stream_get_contents(STDIN), false, flags:JSON_THROW_ON_ERROR);
    if (!preg_match('/^test_[0-9a-f]{24}$/D', $schema)) throw new RuntimeException();
    $db = PDO::connect(getenv('SOHUB_TEST_DSN'), getenv('PGUSER') ?: null, getenv('PGPASSWORD') ?: null);
    $db->exec("SET search_path TO $schema");
    $fixture = new Fixture($db);
    echo $db->query('SELECT pg_backend_pid()')->fetchColumn(), "\n";
    fflush(STDOUT);
    try {
        $fixture->registry->call($caller, Operation::React, $intent, true);
        exit(1);
    } catch (Fault $error) {
        if ($error->reason !== $reason) throw $error;
        exit(0);
    }
}

(function () use ($f, $db, $closed, $room, $enabled, $active, $call, $tool, $deliver, $text, $grant): void {
    $id = $closed['id'];
    $lookup = ['message_id'=>$id];
    $first = ['emojis'=>['👍🏽','👩‍💻','❤️','🇫🇷'], 'comment'=>str_repeat('é', 120)];
    $key = $f->id('react.phone');
    $send = fn (array $input, int $revision, int $status=202, ?string $request=null) =>
        $call(Operation::React, $lookup+$input, $status, request:$request, revision:$revision);
    $read = fn () => $call(Operation::Reactions, $lookup);
    $agent = fn (Operation $op, array $arguments) => $tool($enabled['credential'], $op, $arguments);
    $intent = ['request_id'=>$key, 'expires_at'=>$f->ids['write_time'], 'expected_revision'=>0,
        'input'=>$lookup+['emojis'=>['🎉','🚀'], 'comment'=>'OK']];
    $call(Operation::Reactions, $lookup, 404);
    $send($first, 0, 404);
    $f->check($agent(Operation::React, $intent)['isError']
        && !isset($call(Operation::Message, $lookup)['reactions']), 'No reactions before delivery, even by the sender');
    $deliver();
    $f->check($read() === ['id'=>$id, 'reactions'=>[]], 'Delivered and still unanswered');
    $call(Operation::Reactions, $lookup, 404, 'other');
    $call(Operation::React, $lookup+$first, 404, 'other', revision:0);
    $f->check($tool($active['credential'], Operation::Reactions, $lookup)['isError']
        && $tool($active['credential'], Operation::React, $intent)['isError'], 'A different session cannot access this pair');
    $call(Operation::Reactions, $lookup, 403, 'agent');
    foreach ([['emojis'=>['👍','👍']], ['emojis'=>['x']], ['emojis'=>['🔥🔥']], ['emojis'=>[], 'comment'=>'No'],
        ['emojis'=>['👍'], 'comment'=>str_repeat('é', 121)], ['emojis'=>['👍'], 'actor_id'=>$f->id('person')]] as $bad) {
        $send($bad, 0, 400);
    }
    foreach ([-30, 600] as $seconds) {
        $bad = ['expires_at'=>gmdate('Y-m-d\TH:i:s\Z', time()+$seconds)] + $intent;
        $f->check($agent(Operation::React, $bad)['isError'], 'The retry window is positive and at most five minutes');
    }
    $state = fn () => $f->sql(<<<'SQL'
        SELECT d.*, m.content, m.revision AS message_revision,
            (SELECT count(*) FROM message) AS messages, (SELECT count(*) FROM delivery) AS deliveries,
            (SELECT count(*) FROM form_resolution) AS resolutions
        FROM delivery d JOIN message m ON m.id=d.message_id WHERE m.id=?
        SQL, [$id])->fetch(PDO::FETCH_ASSOC);
    $before = $state();
    $page = fn () => ['result'=>$call(Operation::History, ['contact_point_id'=>$room, 'limit'=>1])];
    $known = RecentWindow::encode($page(), 'v1')['recent'][0];
    $db->exec('LISTEN sohub_change');
    $written = $send($first, 0, 202, $key);
    $phones = ['mine'=>true, 'revision'=>1]+$first;
    $f->check($written === ['id'=>$id, 'reactions'=>[$phones]] && $send($first, 0, 200, $key) === $written,
        'A retry creates neither a second reaction nor a new revision');
    $targets = [];
    foreach ([1, 2] as $index) {
        $signal = json_decode($db->getNotify(PDO::FETCH_ASSOC, 500)['payload'], true, flags:JSON_THROW_ON_ERROR);
        $f->check(array_keys($signal) === ['o','p'], 'Refresh carries no reaction data');
        $targets[] = $signal['p'];
    }
    $f->check(!array_diff([$f->id('phone.point'), $room], $targets) && !$db->getNotify(PDO::FETCH_ASSOC, 50),
        'A single refresh per endpoint');
    $db->exec('UNLISTEN sohub_change');
    $changed = RecentWindow::encode($page(), 'v1,'.$known)['result']['items'];
    $f->check(count($changed) === 1 && $changed[0]['id'] === $id && $changed[0]['reactions'] === [$phones]
        && $call(Operation::Message, $lookup)['reactions'] === [$phones], 'History and get invalidate the old projection');

    // A second authorized client of this exact contact sees the same revision.
    $browser = $f->id('react.browser');
    $f->sql(<<<'SQL'
        INSERT INTO access_context (id,organization_id,actor_id,client_id,session_id,source_id,channel,expires_at,budget_id)
        SELECT ?,organization_id,actor_id,gen_random_uuid(),gen_random_uuid(),source_id,'web',expires_at,budget_id
        FROM access_context WHERE id=?
        SQL, [$browser, $f->id('phone')]);
    $f->sql("INSERT INTO allowed_operation VALUES (?,'messages.send',1),(?,'messages.list',1)", [$browser, $browser]);
    $f->sql('INSERT INTO allowed_contact VALUES (?,?,?)', [$f->id('home'), $browser, $room]);
    $retry = (object) (['input'=>(object) ($lookup+$first)] + $intent);
    $f->check($f->registry->call($browser, Operation::Reactions, (object) $lookup, true)->result === $written
        && !$f->registry->call($browser, Operation::React, $retry, true)->created,
        'The same contact can safely replay a lost response from another client');
    $f->sql('UPDATE access_context SET revoked_at=now() WHERE id=?', [$browser]);
    $send(['emojis'=>[]], 0, 409, $key);
    $send(['emojis'=>[]], 0, 409);

    // Both endpoints can independently use the same request ID.
    $session = $agent(Operation::React, $intent)['structuredContent']['result'];
    $theirs = ['mine'=>false, 'revision'=>1, 'emojis'=>['🎉','🚀'], 'comment'=>'OK'];
    $f->check($session['reactions'] === [['mine'=>true]+$theirs, ['mine'=>false]+$phones]
        && $agent(Operation::Reactions, $lookup)['structuredContent']['result'] === $session
        && $read()['reactions'] === [$phones, $theirs], 'The peer sees only relative identities and the two independent lists');
    $next = ['mine'=>true, 'revision'=>2, 'emojis'=>['🌱']];
    $f->check($send(['emojis'=>['🌱']], 1)['reactions'] === [$next, $theirs]
        && $send($first, 0, 200, $key) === ['id'=>$id, 'reactions'=>[$next, $theirs], 'superseded'=>true],
        'A recognized retry reports the newer revision and cannot restore the old comment');
    $clear = $send(['emojis'=>[]], 2);
    $f->check($clear['reactions'] === [['mine'=>true, 'revision'=>3, 'emojis'=>[]], $theirs]
        && $agent(Operation::Reactions, $lookup)['structuredContent']['result']['reactions'] === [['mine'=>true]+$theirs],
        'Only the actor sees the revision after clearing');
    $send($first, 0, 409);
    $f->check($before === $state(), 'No message, reply, resolution, refresh of the receipt or change to unread status');

    // Withdraw either grant, including for retries and history enrichment.
    $f->sql("DELETE FROM allowed_operation WHERE context_id=? AND operation='messages.send'", [$f->id('phone')]);
    $call(Operation::Reactions, $lookup, 403);
    $send($first, 0, 403, $key);
    $f->check(!isset($call(Operation::Message, $lookup)['reactions'])
        && !isset($page()['result']['items'][0]['reactions']) && $agent(Operation::Reactions, $lookup)['isError'],
        'Read-only access reveals no reactions');
    $grant('phone', Operation::Send);
    $f->sql('DELETE FROM allowed_contact WHERE context_id=? AND contact_id=?', [$enabled['id'], $f->id('phone.point')]);
    $send($first, 0, 404, $key);
    $f->check(!isset($page()['result']['items'][0]['reactions']), 'Peer grant withdrawal also invalidates history');
    $f->sql('INSERT INTO allowed_contact VALUES (?,?,?)', [$f->id('home'), $enabled['id'], $f->id('phone.point')]);

    $blocked = function (array $race, string $reason, ?string $expire = null) use ($db, $f): void {
        $child = proc_open([PHP_BINARY, __FILE__], [['pipe','r'], ['pipe','w'], STDERR], $pipes);
        fwrite($pipes[0], json_encode([$db->query('SELECT current_schema()')->fetchColumn(), $f->id('phone'), $race, $reason], JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        $pid = (int) fgets($pipes[1]);
        $deadline = hrtime(true)+2_000_000_000;
        do {
            $waiting = $f->sql('SELECT pg_backend_pid()=ANY(pg_blocking_pids(?))', [$pid])->fetchColumn();
            if (!$waiting) usleep(10000);
        } while (!$waiting && hrtime(true)<$deadline);
        if ($expire) {
            $f->sql('SELECT pg_sleep(greatest(0,extract(epoch FROM expires_at-clock_timestamp()))) FROM access_context WHERE id=?',
                [$expire]);
        }
        $db->commit();
        fclose($pipes[1]);
        $status = proc_close($child);
        $f->check($waiting && $status === 0, 'Delayed editor sees '.$reason);
    };
    // A competing edit starts before the first transaction commits.
    $db->beginTransaction();
    try {
        $f->sql('SELECT id FROM delivery WHERE message_id=? FOR UPDATE', [$id]);
        $f->sql('UPDATE message_reaction SET revision=4 WHERE message_id=? AND source_id=?', [$id, $f->id('phone.point')]);
        $blocked(['request_id'=>$f->id('react.race'), 'expected_revision'=>3] + $intent, 'stale_revision');
        $f->check($read()['reactions'][0]['revision'] === 4, 'Delayed edit preserved the committed revision');
    } finally {
        if ($db->inTransaction()) $db->rollBack();
    }

    // No row changes during the wait. Only the passage of time invalidates the pair.
    $host = $f->sql('SELECT issuer_id FROM managed_credential WHERE context_id=?', [$enabled['id']])->fetchColumn();
    $original = $f->sql('SELECT expires_at FROM access_context WHERE id=?', [$host])->fetchColumn();
    $f->sql("UPDATE access_context SET expires_at=clock_timestamp()+interval '650 milliseconds' WHERE id=?", [$host]);
    $db->beginTransaction();
    try {
        $f->sql('SELECT id FROM access_context WHERE id=? FOR UPDATE', [$host]);
        $blocked(['request_id'=>$f->id('react.expiry'), 'expected_revision'=>4] + $intent, 'not_found', $host);
    } finally {
        if ($db->inTransaction()) $db->rollBack();
        $f->sql('UPDATE access_context SET expires_at=? WHERE id=?', [$original,$host]);
    }
    $f->check($read()['reactions'][0]['revision'] === 4, 'An expired host cannot receive a delayed edit');

    // A direct delivery between people also supports independent reactions.
    $f->sql('INSERT INTO allowed_contact VALUES (?,?,?),(?,?,?)', [$f->id('home'), $f->id('phone'), $f->id('other.point'),
        $f->id('home'), $f->id('other'), $f->id('phone.point')]);
    $direct = $call(Operation::Send, ['target'=>['kind'=>'contact_point','id'=>$f->id('other.point')],
        'content'=>$text('Hello')], 202);
    $other = ['message_id'=>$direct['id']];
    $delivery = $direct['deliveries'][0];
    $grant('other', Operation::Inbox);
    $grant('other', Operation::Receive);
    $call(Operation::Receive, ['delivery_id'=>$delivery['id'], 'presentation'=>'deferred'], actor:'other', revision:$delivery['revision']);
    $call(Operation::React, $other+$first, 202, 'other', revision:0);
    $f->check($call(Operation::Reactions, $other)['reactions'] === [['mine'=>false]+$phones]
        && $call(Operation::Reactions, $other, actor:'other')['reactions'] === [$phones]
        && $f->sql('SELECT unopened FROM delivery WHERE id=?', [$delivery['id']])->fetchColumn(),
        'Direct person-to-person reaction and lookups keep unread status');
    $f->sql('UPDATE message SET withdrawn_at=now() WHERE id=?', [$direct['id']]);
    $call(Operation::Reactions, $other, 404);
    $f->check(!$f->sql('SELECT 1 FROM message_reaction_request WHERE message_id=?', [$direct['id']])->fetchColumn()
        && !$f->sql('SELECT 1 FROM message_reaction WHERE message_id=?', [$direct['id']])->fetchColumn(),
        'Withdrawal removes reactions and retry records');
    echo "Reaction grants, receipt, replay, independent edits, stale writer, refresh and erasure checks passed.\n";
})();
