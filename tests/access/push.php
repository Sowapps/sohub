<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Infrastructure\Database;
use Sowapps\SoHub\Infrastructure\PushSender;
use Sowapps\SoHub\Infrastructure\WebPush;
use Sowapps\SoHub\Protocol\Fault;
use Sowapps\SoHub\Protocol\Operation;

$private = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
openssl_pkey_export($private, $pem);
$sender = new PushSender($pem, 'mailto:admin@example.org');
$push = new WebPush(new Database($db), $sender, random_bytes(32));
$endpoint = 'https://fcm.googleapis.com/fcm/send/not-a-subscription';
$ctx = $f->id('phone');
foreach (['http://127.0.0.1/', 'https://fcm.googleapis.com.example.org/a', 'https://fcm.googleapis.com@localhost/a'] as $bad) {
    try {
        $push->change($ctx, 'enable', $bad);
        $f->check(false, 'Untrusted destination');
    } catch (Fault $error) {
        $f->check($error->status === 400, 'Untrusted push destination refused');
    }
}
$push->change($ctx, 'enable', $endpoint);
$f->check($push->change($ctx, 'status', $endpoint)['enabled'], 'Opt-in recorded');
$f->check(!str_contains($f->sql('SELECT sealed_endpoint FROM web_push')->fetchColumn(), $endpoint), 'Endpoint sealed');
$f->check($push->change($ctx, 'wake', $endpoint) === [], 'No old alert');
$send = static function (string $destination) use ($f, $endpoint, $sender): int {
    $f->check($destination === $endpoint, 'Subscription round trip');
    $f->check((bool) preg_match('/^vapid t=[\w-]+\.[\w-]+\.[\w-]{86}, k=[\w-]{87}$/D',
        $sender->authorization($destination)), 'Signed wakeup');
    return 201;
};
foreach ([Operation::Receive, Operation::Contacts, Operation::Inbox, Operation::History] as $required) {
    $f->sql('DELETE FROM allowed_operation WHERE context_id = ? AND operation = ?', [$ctx, $required->operation()]);
    $f->check(!$push->tick(static fn () => throw new LogicException('Wake after permission withdrawal')),
        'Skip a subscription with incomplete permissions');
    try {
        $push->change($ctx, 'wake', $endpoint);
        throw new LogicException('Wake without access');
    } catch (Fault $error) {
        $f->check($error->status === 403, 'Recheck permissions on wake');
    }
    $grant('phone', $required);
    $f->sql('UPDATE web_push SET next_check = now()');
}
foreach ([0, 429, 503] as $status) {
    $f->check($push->tick(static fn () => $status) && !$push->change($ctx, 'wake', $endpoint),
        'A transient push failure cannot expose a notification');
    $f->check(!$push->tick(static fn () => throw new LogicException('Immediate retry')),
        'A failed send backs off');
    $f->sql('UPDATE web_push SET next_check = now()');
}
$f->check($push->tick($send), 'Worker sent wakeup to test transport');
$alert = $push->change($ctx, 'wake', $endpoint);
$f->check($alert === ['view' => $ctx, 'contact' => $active['contact_point_id']], 'No private preview');
$f->sql("UPDATE web_push SET next_check = now()");
$f->check(!$push->tick($send), 'No duplicate wakeup');
$push->change($ctx, 'disable', $endpoint);
$f->check(!$push->change($ctx, 'status', $endpoint)['enabled'] && !$push->change($ctx, 'wake', $endpoint), 'Opt-out honored');
foreach ([404, 410] as $status) {
    $push->change($ctx, 'enable', $endpoint);
    $f->check($push->tick(static fn () => $status) && !$push->change($ctx, 'status', $endpoint)['enabled'],
        'A missing subscription is removed');
    $f->check(!$push->tick($send) && !$push->change($ctx, 'wake', $endpoint),
        'An expired endpoint cannot receive another alert');
}
