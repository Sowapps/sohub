<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Identity\Browser;
use Sowapps\SoHub\Infrastructure\BearerIdentity;
use Sowapps\SoHub\Protocol\Operation;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Uid\Uuid;

// Continue the same signed-in person's journey from a separate browser.
$pair = $browser->start();
parse_str(parse_url($pair->getTargetUrl(), PHP_URL_QUERY), $flow);
$code = $issuer->authorize($login, $flow, $org);
$flowCookie = $pair->headers->getCookies()[0];
$paired = $browser->finish(Request::create($redirect, 'GET', ['code' => $code, 'state' => $flow['state']],
    [$flowCookie->getName() => $flowCookie->getValue()]));
$phoneCookie = $paired->headers->getCookies()[0];
$phone = $browser->authenticate(Request::create('/', cookies: [Browser::COOKIE => $phoneCookie->getValue()]), 'web');
$run = static function (string $context, Operation $op, array $data = [], ?string $key = null) use ($f) {
    $payload = $op->writes() ? ['request_id' => $key ?? (string) Uuid::v7(),
        'expires_at' => $f->ids['until'] ??= gmdate('Y-m-d\TH:i:s\Z', time() + 180),
        'input' => (object) $data] : $data;
    return $f->registry->call($context, $op, (object) $payload)->result;
};
$name = ['name' => 'Private test host', 'valid_until' => gmdate('Y-m-d\TH:i:s\Z', time() + 900)];
$new = $name + ['create_device' => true];
$deny(fn () => $run($phone, Operation::Enroll, $new));
$challenge = $run($ctx, Operation::PairStart);
$proof = ['challenge_id' => $challenge['id']];
$offer = $run($phone, Operation::PairOffer, $proof + ['name' => 'Phone', 'code' => $challenge['code']]);
$f->check($offer['accepted'], 'Signed-in second browser proves possession');
$review = $run($ctx, Operation::PairReview, $proof);
$run($ctx, Operation::PairConfirm, $proof + ['candidate_id' => $review['candidate']['id']]);
$deny(fn () => $run($phone, Operation::Enroll, $name));
$deny(fn () => $run($phone, Operation::Enroll, $new + ['device_id' => $f->id('ghost')]));
$f->sql('UPDATE installation SET device_addition_closed = true');
$deny(fn () => $run($phone, Operation::Enroll, $new));
$f->sql('UPDATE installation SET device_addition_closed = false');
$host = $run($phone, Operation::Enroll, $new, $f->id('first.host'));
$f->check(!isset($run($phone, Operation::Enroll, $new, $f->id('first.host'))['credential']), 'No duplicate credential');
$credential = (new BearerIdentity($store))->authenticate(Request::create('/', server: [
    'HTTP_AUTHORIZATION' => 'Bearer '.$host['credential']]), 'api');
$binding = ['instance' => $f->id('run'), 'name' => 'Agent', 'valid_until' => $name['valid_until']];
$registered = $run($credential, Operation::Register, $binding);
$contacts = $run($phone, Operation::Contacts)['items'];
$f->check(array_column($contacts, 'id') === [$registered['contact_point_id']], 'Host session appears on phone');
$f->check(!$run($ctx, Operation::Contacts)['items'], 'No other browser grant');
$renew = $browser->start();
parse_str(parse_url($renew->getTargetUrl(), PHP_URL_QUERY), $again);
$flowKey = $renew->headers->getCookies()[0];
$deviceKey = $paired->headers->getCookies()[2];
$renewed = $browser->finish(Request::create($redirect, 'GET', [
    'code' => $issuer->authorize($login, $again, $org), 'state' => $again['state'],
], [$flowKey->getName() => $flowKey->getValue(), $deviceKey->getName() => $deviceKey->getValue()]));
$againId = $browser->authenticate(Request::create('/', cookies: [
    Browser::COOKIE => $renewed->headers->getCookies()[0]->getValue(),
]), 'web');
$f->check(array_column($run($againId, Operation::Contacts)['items'], 'id') === [$registered['contact_point_id']]
    && !$run($ctx, Operation::Contacts)['items'], 'SSO renewal preserves live contacts only on the same device');
$sent = $run($phone, Operation::Send, ['target' => (object) ['kind' => 'contact_point', 'id' => $contacts[0]['id']],
    'content' => (object) ['type' => 'text', 'version' => 1, 'text' => 'Hello from the phone']]);
$pending = $run($credential, Operation::Poll)['items'];
$f->check(count($pending) === 1 && $pending[0]['instance'] === $binding['instance']
    && $pending[0]['id'] === $sent['deliveries'][0]['id'], 'Only the chosen instance has pending work');

// Simulate only the terminal boundary and require the browser to acknowledge the return itself.
$effect = static function (Operation $operation, array $fields, int $revision) use ($credential, $f) {
    return $f->registry->call($credential, $operation, (object) [
        'request_id' => (string) Uuid::v7(), 'expected_revision' => $revision,
        'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 30), 'input' => (object) $fields,
    ])->result;
};
$dispatched = $effect(Operation::Dispatch, ['delivery_id' => $pending[0]['id'],
    'instance' => $binding['instance']], $pending[0]['revision']);
$effect(Operation::Acknowledge, ['delivery_id' => $pending[0]['id'], 'attempt_id' => $dispatched['attempt_id'],
    'evidence' => 'transmitted'], $dispatched['revision']);
$answer = $run($registered['id'], Operation::Send, ['in_reply_to' => $sent['id'],
    'content' => (object) ['type' => 'text', 'version' => 1, 'text' => 'Correlated test reply']]);
$f->check($answer['in_reply_to'] === $sent['id'], 'Synthetic terminal boundary, correlated reply');
