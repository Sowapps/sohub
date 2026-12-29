<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Infrastructure\Database;
use Sowapps\SoHub\Infrastructure\PushSender;
use Sowapps\SoHub\Infrastructure\WebPush;
use Symfony\Component\Uid\Uuid;

// Runs after the sessions fixture: $active is the open session owned by the phone view.
$private = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
openssl_pkey_export($private, $pem);
$push = new WebPush(new Database($db), new PushSender($pem, 'mailto:admin@example.org'), random_bytes(32));
$endpoint = 'https://fcm.googleapis.com/fcm/send/alert-subscription';
$ctx = $f->id('phone');
$contact = $active['contact_point_id'];
$instance = $f->id('live.run');
$sent = [];
$send = static function (string $destination) use (&$sent): int {
    $sent[] = $destination;
    return 201;
};
$state = function (string $state, ?string $incident, string $age = '0 seconds') use ($f, $contact, $instance): void {
    $f->sql('INSERT INTO session_activity (contact_id, instance_id, state, observed_at, intervention, request_id, client)
        VALUES (?, ?, ?, statement_timestamp() - ?::interval, ?, gen_random_uuid(), \'codex\')
        ON CONFLICT (contact_id) DO UPDATE SET instance_id = excluded.instance_id, state = excluded.state,
        observed_at = excluded.observed_at, intervention = excluded.intervention',
        [$contact, $instance, $state, $age, $incident]);
    $f->sql('UPDATE web_push SET next_check = now()');
};
$drain = function () use ($f, $push, $ctx, $endpoint): void {
    $f->sql('UPDATE web_push SET last_delivery = NULL');
    while ($push->tick(static fn () => 201)) {
        $push->change($ctx, 'wake', $endpoint);
        $f->sql('UPDATE web_push SET next_check = now()');
    }
};
$push->change($ctx, 'enable', $endpoint);
$drain();
$one = (string) Uuid::v7();
$two = (string) Uuid::v7();

$f->sql('UPDATE web_push SET next_check = now()');
$f->check(!$push->tick($send) && !$push->change($ctx, 'wake', $endpoint), 'No activity, no alert');
foreach ([['working', $one, '0 seconds'], ['permission', null, '0 seconds'], ['permission', $one, '16 seconds']] as [$kind, $id, $age]) {
    $state($kind, $id, $age);
    $f->check(!$push->tick($send), "Ineligible activity ($kind, $age) sends nothing");
}

$state('permission', $one);
$f->check($push->tick($send) && $sent === [$endpoint], 'Confirmed permission intervention is sent');
$shown = [['contact'=>$contact,'kind'=>'permission']];
$f->check($push->current($ctx,$endpoint,$shown)===[true], 'A fresh permission is current without consuming its wake');
$f->check($push->change($ctx, 'wake', $endpoint) === ['view' => $ctx, 'contact' => $contact,
    'name'=>$f->sql('SELECT name FROM contact_point WHERE id=?', [$contact])->fetchColumn(), 'intervention' => true],
    'Wake reports the exact session name and intervention without content');
$f->sql('UPDATE web_push SET next_check = now()');
$f->check(!$push->tick($send) && count($sent) === 1, 'No duplicate push for the same incident');
$state('permission', $one);
$f->check(!$push->tick($send), 'A fresh observation of the same incident stays quiet');
$state('working', $one);
$f->check($push->current($ctx,$endpoint,$shown)===[false], 'Clear a displayed permission when the session resumes');
$f->check(!$push->change($ctx, 'wake', $endpoint), 'No alert after the state clears');
$state('permission', $two);
$f->check($push->tick($send) && count($sent) === 2, 'A new incident is sent');

// Failure restores the incident for a later retry and never leaks the endpoint.
$three = (string) Uuid::v7();
$state('permission', $three);
$f->check($push->tick(static fn () => 503) && !$push->change($ctx, 'wake', $endpoint), 'A failed send exposes no alert');
$f->check(!$push->tick(static fn () => throw new LogicException('Immediate retry')), 'A failed send backs off');
$f->sql('UPDATE web_push SET next_check = now()');
$f->check($push->tick($send) && count($sent) === 3, 'The incident is retried');
$state('permission', (string) Uuid::v7());
$f->check($push->tick(static fn () => 410) && !$push->change($ctx, 'status', $endpoint)['enabled'],
    'A gone subscription is removed');
$push->change($ctx, 'enable', $endpoint);
$drain();

// Regular messages keep flowing and share the schedule with incidents.
$state('permission', (string) Uuid::v7());
$f->check($push->tick($send) && count($sent) === 4, 'Incident sent before the next regular check');

// Exact current session: closing, another binding, another caller or lost grant each cancel the alert.
$state('permission', $id = (string) Uuid::v7());
// Simulate a distinct signal arriving at each state. Reading one consumes that signal.
$signal = static function () use ($f, $id): void {
    $f->sql("UPDATE web_push SET last_intervention = ?, pending_wakes = jsonb_build_object(?::text, 'permission'::text)",
        [$id, $id]);
};
$signal();
$f->check($push->change($ctx, 'wake', $endpoint)['intervention'] ?? false, 'Eligible before the checks');
$signal();
$f->sql('UPDATE session_activity SET instance_id = ?', [$f->id('renewed')]);
$f->check($push->current($ctx,$endpoint,$shown)===[false], 'A replacement instance cannot keep the alert');
$f->check(!$push->change($ctx, 'wake', $endpoint) && !$push->tick($send), 'Another instance is never current');
$f->sql('UPDATE session_activity SET instance_id = ?', [$instance]);
$grant = $f->sql('SELECT organization_id FROM allowed_contact WHERE context_id = ? AND contact_id = ?', [$ctx, $contact])->fetchColumn();
$f->sql('DELETE FROM allowed_contact WHERE context_id = ? AND contact_id = ?', [$ctx, $contact]);
$f->check($push->current($ctx,$endpoint,$shown)===[false], 'A displayed alert loses its grant too');
$signal();
$f->sql('UPDATE web_push SET next_check = now()');
$f->check(!$push->change($ctx, 'wake', $endpoint) && !$push->tick($send), 'A lost contact grant stops the alert');
$f->sql('INSERT INTO allowed_contact VALUES (?, ?, ?)', [$grant, $ctx, $contact]);
$signal();
$f->check($push->change($ctx, 'wake', $endpoint)['intervention'] ?? false, 'Grant restored');
$signal();
$f->sql('UPDATE contact_point SET ended_at = now() WHERE id = ?', [$contact]);
$f->check(!$push->change($ctx, 'wake', $endpoint), 'A closed session raises no alert');
$f->check(!str_contains(json_encode($f->sql('SELECT * FROM web_push')->fetchAll()), $endpoint), 'No endpoint leak');
