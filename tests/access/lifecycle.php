<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

// Runs after held.php. A message outlives the sign-in that sent it, and its author can take it back.
use Sowapps\SoHub\Infrastructure\Database;
use Sowapps\SoHub\Protocol\Operation;
use Symfony\Component\HttpFoundation\Request;

$life = new Database($db);
$life->run("UPDATE message SET expires_at = clock_timestamp() - interval '1 minute' WHERE target_id IN (?, ?)
    AND expires_at > clock_timestamp()", [$contact, $otherContact]);
// Straight to the registry: the previous exercise deliberately used up this host's request budget.
$lifeHost = $life->run('SELECT context_id FROM managed_credential WHERE fingerprint = ?', [hash('sha256', $key)])->fetchColumn();
$polled = static fn (array $message): bool => str_contains(json_encode($f->registry->call($lifeHost, Operation::Poll, (object) [])->result), $message['deliveries'][0]['id']);
$fresh = static function (string $body, ?string $timing = null) use ($deliver, $contact, $shorten): array {
    $message = $deliver($contact, $body, $timing);
    $shorten($message['id'], '20 hours');
    return $message;
};
$senderOf = static fn (string $id) => $life->run('SELECT context_id FROM message_audit WHERE message_id = ?', [$id])->fetchColumn();

$ahead = $fresh('Written first');
$sent = $fresh('Written before the sign-in ended');
$context = $senderOf($sent['id']);
$until = $life->run('SELECT expires_at FROM access_context WHERE id = ?', [$context])->fetchColumn();
$f->check($polled($ahead) && !$polled($sent), 'Waiting messages are offered in order');
// Natural expiry: the context ends by itself, one second from its last message.
$life->run("UPDATE access_context SET expires_at = clock_timestamp() - interval '1 millisecond' WHERE id = ?", [$context]);
$f->check($polled($ahead), 'The message survives the natural end of the sign-in');
// The host does take it: a poll that offers a message the dispatch refuses would stall the whole session.
$take = static function (array $message) use ($f, $life, $lifeHost, $contact): int {
    $row = $life->run('SELECT d.id, d.revision, m.target_instance_id AS instance FROM delivery d JOIN message m ON m.id = d.message_id WHERE m.id = ?',
        [$message['id']])->fetch(PDO::FETCH_ASSOC);
    try {
        return $f->registry->call($lifeHost, Operation::Dispatch, (object) ['request_id' => (string) Symfony\Component\Uid\Uuid::v4(),
            'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 20), 'expected_revision' => $row['revision'],
            'input' => (object) ['delivery_id' => $row['id'], 'instance' => $row['instance']]])->result['content'] ? 200 : 0;
    } catch (Sowapps\SoHub\Protocol\Fault $fault) {
        return $fault->status;
    }
};
$life->run('UPDATE access_context SET revoked_at = clock_timestamp() WHERE id = ?', [$context]);
$f->check($take($ahead) === 403, 'The host cannot take a message from a withdrawn access');
$life->run('UPDATE access_context SET revoked_at = NULL WHERE id = ?', [$context]);
$f->check($take($ahead) === 200, 'The host can take a message sent before a natural sign-in end');
$life->run("UPDATE message SET expires_at = clock_timestamp() - interval '1 second' WHERE id = ?", [$ahead['id']]);
$f->check($polled($sent), 'The following message is then offered');
$life->run("UPDATE message SET created_at = clock_timestamp() - interval '25 hours' WHERE id = ?", [$sent['id']]);
$f->check(!$polled($sent), 'Never beyond a day after acceptance');
$life->run('UPDATE message SET created_at = clock_timestamp() WHERE id = ?', [$sent['id']]);
$f->check(!$polled($sent), 'Nothing dated after the end of the access is delivered');
$life->run("UPDATE message SET created_at = clock_timestamp() - interval '1 minute' WHERE id = ?", [$sent['id']]);
$f->check($polled($sent), 'The same message is offered again within the rule');
$life->run('UPDATE access_context SET revoked_at = clock_timestamp() WHERE id = ?', [$context]);
$f->check(!$polled($sent), 'A withdrawn access delivers nothing');
$life->run('UPDATE access_context SET revoked_at = NULL WHERE id = ?', [$context]);

// Signing out revokes the login, even when the access had already ended.
$db->beginTransaction();
$hasLogin = (bool) $life->run("SELECT 1 FROM information_schema.tables WHERE table_name = 'web_login'")->fetchColumn();
$f->check($hasLogin, 'The login table exists');
$login = $life->run('SELECT l.id FROM login_session l JOIN web_login w ON w.login_id = l.id WHERE w.context_id = ?', [$context])->fetchColumn();
if ($login) {
    $life->run('UPDATE login_session SET revoked_at = clock_timestamp() WHERE id = ?', [$login]);
    $f->check(!$polled($sent), 'A sign-out stops the waiting message');
}
$db->rollBack();
$life->run('UPDATE access_context SET expires_at = ? WHERE id = ?', [$until, $context]);

$post = static fn (string $body, string $view, array $headers = []) => $web->handle(Request::create($origin.'/app/withdraw', 'POST',
    server: $headers + ['HTTP_AUTHORIZATION' => 'Bearer test-web-phone', 'HTTP_X_SOHUB_VIEW' => $view, 'HTTP_ORIGIN' => $origin], content: $body))->getStatusCode();
$f->check($post($sent['id'], $f->id('other')) === 403 && $post('not-an-id', $ctx) === 400, 'Another view or a malformed identifier is refused');
$withdraw = static function (string $id, string $viewer) use ($f): int {
    try {
        $f->registry->withdraw($viewer, $id);
    } catch (Sowapps\SoHub\Protocol\Fault $fault) {
        return $fault->status;
    }
    return 204;
};
$f->check($withdraw((string) Symfony\Component\Uid\Uuid::v7(), $ctx) === 404, 'An unknown message is hidden');
$f->check($withdraw($sent['id'], $f->id('other')) === 404 && $polled($sent), 'Another person cannot withdraw it');
$f->check($withdraw($sent['id'], $ctx) === 204 && !$polled($sent), 'A withdrawn message leaves the queue');
$f->check($withdraw($sent['id'], $ctx) === 204, 'Withdrawing twice is the same result');
$kept = $life->run('SELECT d.state, m.withdrawn_at IS NOT NULL AS taken FROM message m JOIN delivery d ON d.message_id = m.id WHERE m.id = ?',
    [$sent['id']])->fetch(PDO::FETCH_ASSOC);
$f->check($kept === ['state' => 'expired', 'taken' => true], 'The withdrawal is recorded');

// Forcing hands over this message and every earlier one, never a later one, during work if needed.
$force = static function (string $id, string $viewer) use ($f): int {
    try {
        $f->registry->force($viewer, $id);
    } catch (Sowapps\SoHub\Protocol\Fault $fault) {
        return $fault->status;
    }
    return 204;
};
$capabilities = $life->run('SELECT capabilities FROM contact_point WHERE id = ?', [$contact])->fetchColumn();
$held = array_map($fresh, ['Held first', 'Held second', 'Held third']);
$life->run("UPDATE contact_point SET capabilities = capabilities - 'turn.steer.v1' WHERE id = ?", [$contact]);
$f->check($force($held[1]['id'], $ctx) === 403, 'A session without guidance cannot be forced');
$life->run("UPDATE contact_point SET capabilities = (capabilities - 'turn.steer.v1') || '[\"turn.steer.v1\"]' WHERE id = ?", [$contact]);
$f->check($force($held[1]['id'], $f->id('other')) === 404, 'Another person cannot force it');
$offered = static fn (): array => json_decode(json_encode($f->registry->call($lifeHost, Operation::Poll, (object) [])->result), true)['items'];
$mine = static fn (array $items): array => array_values(array_filter($items, static fn ($item) => $item['contact_point_id'] === $contact));
$f->check(!isset($mine($offered())[0]['guide_at']), 'An ordinary message waits for the end of work');
$f->check($force($held[1]['id'], $ctx) === 204 && $force($held[1]['id'], $ctx) === 204, 'Forcing twice is the same result');
$marked = $life->run('SELECT count(forced_at) FROM message WHERE id IN (?, ?, ?)', array_column($held, 'id'))->fetchColumn();
$f->check($marked === 2 && !$life->run('SELECT forced_at FROM message WHERE id = ?', [$held[2]['id']])->fetchColumn(), 'Only the series up to this message is forced');
$first = $mine($offered())[0];
$f->check($first['id'] === $held[0]['deliveries'][0]['id'] && abs(strtotime($first['guide_at']) - time()) < 5, 'The oldest one leaves first, in the current work');
// Forced after a poll: the host that prepared a dispatch before is refused and asks again.
$third = $life->run('SELECT d.revision FROM delivery d WHERE d.message_id = ?', [$held[2]['id']])->fetchColumn();
$f->check($first['revision'] === (int) $held[0]['deliveries'][0]['revision'] + 1 && $third === $held[2]['deliveries'][0]['revision'],
    'Forcing changes the revision of the series only');
$content = $f->registry->call($lifeHost, Operation::Dispatch, (object) ['request_id' => (string) Symfony\Component\Uid\Uuid::v4(),
    'expected_revision' => $first['revision'], 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 30),
    'input' => (object) ['delivery_id' => $first['id'], 'instance' => $first['instance']]])->result['content'];
$f->check($content->timing === 'steer' && $content->text === 'Held first', 'The session receives it as guidance');
$f->check($force($held[0]['id'], $ctx) === 409, 'A message a session may already have is never handed over again');
// An uncertain message is never sent again, but it does not hold the ones a person forces.
$life->run("UPDATE delivery SET state = 'unknown' WHERE message_id = ?", [$held[0]['id']]);
$f->check($mine($offered())[0]['id'] === $held[1]['deliveries'][0]['id'], 'A forced message passes over an uncertain one');
$life->run("UPDATE delivery SET state = 'transmitted' WHERE message_id = ?", [$held[1]['id']]);
$f->check($mine($offered()) === [], 'An ordinary one still waits behind it');
$life->run("UPDATE message SET expires_at = clock_timestamp() - interval '1 minute' WHERE id IN (?, ?, ?)", array_column($held, 'id'));
// A message sent for the current work takes the ordinary ones before it along, and passes over an uncertain one.
$queued = array_map($fresh, ['Lost before', 'Ordinary before', 'Sent during work', 'Ordinary after']);
$life->run("UPDATE delivery SET state = 'unknown' WHERE message_id = ?", [$queued[0]['id']]);
$life->run("UPDATE message SET expires_at = clock_timestamp() - interval '1 minute' WHERE id IN (?, ?)", [$queued[2]['id'], $queued[3]['id']]);
$now = $fresh('Forced now', 'steer');
$f->check($life->run('SELECT forced_at IS NOT NULL FROM message WHERE id = ?', [$queued[1]['id']])->fetchColumn()
    && $mine($offered())[0]['id'] === $queued[1]['deliveries'][0]['id'], 'The ordinary message before it leaves first, during the work');
$life->run("UPDATE delivery SET state = 'transmitted' WHERE message_id = ?", [$queued[1]['id']]);
$f->check($mine($offered())[0]['id'] === $now['deliveries'][0]['id'], 'Then the forced one, over the uncertain one');
$life->run("UPDATE message SET expires_at = clock_timestamp() - interval '1 minute' WHERE id IN (?, ?)", [$queued[0]['id'], $now['id']]);
$life->run('UPDATE contact_point SET capabilities = ?::jsonb WHERE id = ?', [$capabilities, $contact]);

// A session about to end is not offered a message that its dispatch would refuse.
$soon = $fresh('Close to the end');
$ownContext = $life->run("SELECT c.id, c.expires_at FROM access_context c JOIN managed_credential k ON k.context_id = c.id AND k.kind = 'session' WHERE c.source_id = ?", [$contact])->fetch(PDO::FETCH_ASSOC);
$f->check($polled($soon), 'A session with time left receives it');
$life->run("UPDATE access_context SET expires_at = clock_timestamp() + interval '20 seconds' WHERE id = ?", [$ownContext['id']]);
$f->check(!$polled($soon), 'A session about to end is offered nothing');
$life->run('UPDATE access_context SET expires_at = ? WHERE id = ?', [$ownContext['expires_at'], $ownContext['id']]);
$withdraw($soon['id'], $ctx);

$next = $deliver($contact, 'Already handed over');
$life->run("INSERT INTO delivery_attempt (id, organization_id, context_id, delivery_id, instance_id, request_id, request_expires_at, expected_revision, submit_before)
    SELECT gen_random_uuid(), d.organization_id, ?, d.id, m.target_instance_id, gen_random_uuid(), clock_timestamp() + interval '1 minute', d.revision,
        clock_timestamp() + interval '1 minute' FROM delivery d JOIN message m ON m.id = d.message_id WHERE m.id = ?", [$lifeHost, $next['id']]);
$f->check($withdraw($next['id'], $ctx) === 409, 'A message being handed to the session stays there');
