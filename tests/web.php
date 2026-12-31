<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Http\Web;
use Symfony\Component\HttpFoundation\Request;

$association = new Sowapps\SoHub\Http\AndroidAssociation(str_repeat('ab', 32));
$links = '/.well-known/assetlinks.json';
$public = $association->handle(Request::create($links));
$f->check($public->getStatusCode() === 200 && json_decode($public->getContent(), true) === [[
    'relation' => ['delegate_permission/common.handle_all_urls', 'delegate_permission/common.use_as_origin'],
    'target' => ['namespace' => 'android_app', 'package_name' => 'com.sowapps.sohub',
        'sha256_cert_fingerprints' => [implode(':', array_fill(0, 32, 'AB'))]],
]], 'Only the public Android association is present');
$f->check($association->handle(Request::create($links.'?probe=1'))->getContent() === $public->getContent(),
    'Query values never affect the public association');
$head = $association->handle(Request::create($links, 'HEAD'));
$f->check($head->getStatusCode() === 200 && $head->getContent() === '', 'No HEAD body');
$f->check($association->handle(Request::create($links, 'POST', server: ['HTTP_X_HTTP_METHOD_OVERRIDE'=>'GET']))
    ->getStatusCode() === 405, 'Only real reads are public');
$f->check($association->handle(Request::create($links.'.other'))->getStatusCode() === 404,
    'No neighbouring path');
$f->check((new Sowapps\SoHub\Http\AndroidAssociation('invalid'))->handle(Request::create($links))
    ->getStatusCode() === 404, 'Never echo malformed configuration');

$web = new Web($f->registry, $f, 'https://hub.test');
$browser = function (string $path, string $actor = 'phone', array $headers = [], ?array $body = null) use ($web, $f) {
    return $web->handle(Request::create('https://hub.test/app/'.$path, $body ? 'POST' : 'GET', server: $headers + [
        'HTTP_AUTHORIZATION' => 'Bearer test-web-'.$actor, 'HTTP_X_SOHUB_VIEW' => $f->id($actor),
        'HTTP_ACCEPT_LANGUAGE' => 'en-US', 'CONTENT_TYPE' => 'application/json',
        'HTTP_ORIGIN' => 'https://hub.test',
    ], content: $body ? json_encode($body, JSON_THROW_ON_ERROR) : null));
};
$f->check($browser('', 'unknown')->getStatusCode() === 401, 'No anonymous shell');
$home = $browser('');
require __DIR__.'/preferences.php';
$outboxKey = static fn ($value, $view) => $web->handle(Request::create('https://hub.test/app/outbox-key',
    cookies: [\Sowapps\SoHub\Identity\Browser::COOKIE => $value], server: [
        'HTTP_AUTHORIZATION' => 'Bearer test-web-phone', 'HTTP_X_SOHUB_VIEW' => $view,
    ]));
$secret = bin2hex(random_bytes(32));
$key = $outboxKey($secret, $f->id('phone'));
$f->check($key->isSuccessful() && strlen($key->getContent()) === 32
    && $key->headers->hasCacheControlDirective('no-store'), 'Outbox key available only for current browser view');
$f->check($outboxKey($secret, $f->id('other'))->getStatusCode() === 403
    && $browser('outbox-key')->getStatusCode() === 403, 'Outbox rejects stale view and missing login');
$f->check($key->getContent() !== $outboxKey(bin2hex(random_bytes(32)), $f->id('phone'))->getContent(),
    'Separate browser logins do not share an outbox key');
$f->check($browser('', headers: ['HTTP_X_SOHUB_CHECK' => '1'])->getStatusCode() === 204, 'Explicit view probe');
$f->check($browser('', headers: ['HTTP_X_SOHUB_VIEW' => $f->id('other')])->getStatusCode() === 403, 'Wrong view');
$f->check($home->getStatusCode() === 200 && str_contains($home->getContent(), 'lang="en"'), 'English shell');
$f->check(str_contains($home->headers->get('Content-Security-Policy'), "frame-ancestors 'none'"), 'Frame policy');
$f->check(str_contains($browser('', headers: ['HTTP_ACCEPT_LANGUAGE' => 'fr-FR'])->getContent(), 'lang="fr"'), 'French shell');
$f->check(!str_contains($browser('', 'limited')->getContent(), 'data-view="contacts"'), 'Hidden navigation');
$f->check(!str_contains($browser('', 'limited')->getContent(), '<form>'), 'Hidden composer');
$deviceView = json_decode($browser('v1/devices.list.v1')->getContent(), true, flags: JSON_THROW_ON_ERROR);
$f->check($deviceView === $f->api('phone', 'devices.list.v1', 200), 'Same list in app and API');
$f->check($browser('v1/contacts.list.v1', 'limited')->getStatusCode() === 403, 'Direct hidden operation denied');
$f->check($browser('v1/devices.list.v1', 'outsider', ['HTTP_X_SOHUB_VIEW' => $f->id('phone')])->getStatusCode() === 403,
    'An old page cannot act in a different context');
$webWrite = $f->write('web');
$f->check($browser('v1/messages.send.v1', headers: ['HTTP_ORIGIN' => 'https://other.test'], body: $webWrite)
    ->getStatusCode() === 403, 'Cross-origin post denied');
$f->check($browser('v1/messages.send.v1', body: $webWrite)->getStatusCode() === 202, 'Web acceptance');
$f->check($browser('v1/messages.send.v1', body: $webWrite)->getStatusCode() === 200, 'Web replay');
$f->check($browser('v1/messages.send.v1', 'outsider', body: $webWrite)->getStatusCode() === 404,
    'No cross-organization send');

$f->sql("DELETE FROM allowed_operation WHERE context_id = ? AND operation = 'messages.send'", [$f->id('phone')]);
$readOnly = $browser('')->getContent();
$f->check($browser('preferences')->getStatusCode() === 403
    && $browser('preferences', body: ['mode' => 'steer', 'expected_revision' => 2])->getStatusCode() === 403,
    'No preference access after revocation');
$f->check($outboxKey($secret, $f->id('phone'))->getStatusCode() === 403, 'Outbox key requires live send access');
$f->check(str_contains($readOnly, 'id="conversation"') && str_contains($readOnly, 'id="sync"')
    && !str_contains($readOnly, '<form>'), 'History remains available without a composer');
$f->check($browser('v1/messages.send.v1', body: $webWrite)->getStatusCode() === 403, 'Revoked send cannot be replayed');
$f->sql("INSERT INTO allowed_operation VALUES (?, 'messages.send', 1)", [$f->id('phone')]);

$html = $home->getContent();
$f->check(strpos($html, '<nav class="tabs"') > strpos($html, '</main>'), 'Navigation follows the mobile screen');
$f->check(str_contains($html, 'id="sync" title="Refresh" aria-label="Refresh"'), 'Accessible refresh icon');
$f->check(str_contains($html, 'class="compose"') && str_contains($html, 'aria-label="Message"'),
    'Compact composer retains an accessible name');
