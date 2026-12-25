<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

// Runs after activity.php and reuses its two live sessions and authorized phone.
use Sowapps\SoHub\Infrastructure\{Database, Queue\HeldMessages};
use Sowapps\SoHub\Protocol\Operation;
use Symfony\Component\Uid\Uuid;

$heldDb = new Database($db);
$heldQueue = new HeldMessages($heldDb);
$shorten = static fn (string $id, string $left) => $heldDb->run(
    'UPDATE message SET expires_at = date_trunc(\'second\', clock_timestamp()) + ?::interval WHERE id = ?', [$left, $id]);
$remaining = static fn (string $id): int => (int) $heldDb->run(
    'SELECT extract(epoch FROM expires_at - clock_timestamp())::int FROM message WHERE id = ?', [$id])->fetchColumn();
$rename = static fn (string $id, string $name) => $heldDb->run('UPDATE contact_point SET name = ? WHERE id = ?', [$name, $id]);
$heldName = 'Held session';
$rename($contact, $heldName);
$rename($otherContact, $heldName);
$f->check($heldQueue->extend($heldName, (string) Uuid::v7(), true) === null, 'Two sessions with one name are refused');
$rename($otherContact, 'Other session');
$heldDb->run('UPDATE message SET expires_at = clock_timestamp() - interval \'1 minute\' WHERE target_id IN (?, ?)
    AND expires_at > clock_timestamp()', [$contact, $otherContact]);

$first = $deliver($contact, 'Blocked question');
$second = $deliver($contact, 'Second question');
$foreign = $deliver($otherContact, 'Other session');
foreach ([$first, $second, $foreign] as $fresh) $shorten($fresh['id'], '15 minutes');
$f->check($heldQueue->tick() === 0, 'A comfortable deadline is left alone');
$shorten($first['id'], '2 minutes');
$f->check($heldQueue->tick() === 1 && $remaining($first['id']) > 600, 'A waiting phone message is renewed before it expires');
$f->check($heldQueue->tick() === 0, 'Renewal is not repeated on every pass');

$preview = $heldQueue->extend($heldName, (string) Uuid::v7(), false);
$f->check($preview['messages'] === 2 && $remaining($second['id']) < 3600, 'The preview changes nothing');
$request = (string) Uuid::v7();
$applied = $heldQueue->extend($heldName, $request, true);
$f->check($applied['messages'] === 2 && $remaining($second['id']) > 1000 && $remaining($foreign['id']) <= 900,
    'Only the named session is extended');
$f->check((int) $heldDb->run("SELECT count(*) FROM management_receipt WHERE request_id = ? AND operation = 'queue.extend'",
    [$request])->fetchColumn() === 1, 'The extension leaves one receipt');
$f->check($remaining($first['id']) <= 86400, 'Never beyond a day after acceptance');
$f->check($heldQueue->extend('No such session', (string) Uuid::v7(), true) === null, 'An unknown name is refused');

// A text declined by the relay on a free session is not kept in front of the others.
$state = static fn (string $name) => $heldDb->run('UPDATE session_activity SET state = ?, observed_at = clock_timestamp() WHERE contact_id = ?', [$name, $contact]);
$db->beginTransaction();
$heldDb->run("INSERT INTO delivery_attempt (id, organization_id, context_id, delivery_id, instance_id, request_id, request_expires_at,
        expected_revision, submit_before, outcome)
    SELECT gen_random_uuid(), d.organization_id, b.context_id, d.id, b.instance_id, gen_random_uuid(), clock_timestamp(), 1,
        clock_timestamp(), 'deferred' FROM delivery d JOIN host_binding b ON b.target_id = ? AND b.revoked_at IS NULL WHERE d.message_id = ?",
    [$contact, $second['id']]);
$shorten($second['id'], '2 minutes');
$state('idle');
$f->check($heldQueue->tick() === 0, 'A text the relay cannot type expires normally');
$state('working');
$f->check($heldQueue->tick() === 1, 'A deferral during work is still held');
$db->rollBack();

// An attempt, an expired message or a withdrawn viewer never comes back.
$shorten($second['id'], '-1 minute');
$f->check($heldQueue->extend($heldName, (string) Uuid::v7(), true)['messages'] === 1, 'An expired message stays expired');
$db->beginTransaction();
$heldDb->run('UPDATE access_context SET revoked_at = clock_timestamp() WHERE id = (SELECT context_id FROM message_audit WHERE message_id = ?)',
    [$first['id']]);
$shorten($first['id'], '2 minutes');
$f->check($heldQueue->tick() === 0, 'A withdrawn sender stops the renewal');
$db->rollBack();
$heldDb->run('UPDATE message SET expires_at = clock_timestamp() - interval \'1 minute\' WHERE id IN (?, ?)',
    [$first['id'], $foreign['id']]);
