<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Identity\Browser;
use Sowapps\SoHub\Infrastructure\CurrentAccess;
use Sowapps\SoHub\Protocol\Operation;
use Symfony\Component\HttpFoundation\Request;

$browser = new Browser($store, $issuer, 'https://hub.example.org', $client);
$start = $browser->start();
parse_str(parse_url($start->getTargetUrl(), PHP_URL_QUERY), $params);
$cookie = $start->headers->getCookies()[0];
$auth = $issuer->authorize($login, $params, $org);
$callback = fn ($state) => Request::create($redirect, 'GET', ['code' => $auth, 'state' => $state],
    [$cookie->getName() => $cookie->getValue()]);
$deny(fn () => $browser->finish($callback('wrong')));
$finish = $browser->finish($callback($params['state']));
$deny(fn () => $browser->finish($callback($params['state'])));
$installed = $finish->headers->getCookies()[0];
$f->check($installed->isHttpOnly() && $installed->isSecure(), 'Secure session');
$f->check($installed->getExpiresTime() === strtotime($accounts->person($login)['deadline'])
    && !$cookie->getExpiresTime(), 'Persist only the authorized lifetime, never the challenge');
$request = Request::create('https://hub.example.org/app/', cookies: [Browser::COOKIE => $installed->getValue()]);
$f->check(!$browser->authenticate($request, 'mcp'), 'No cookie on MCP');
$ctx = $browser->authenticate($request, 'web');
$f->check($f->registry->visible($ctx) === [Operation::PairOffer], 'No device grants until enrolled');
$browser->computer($ctx, 'Office');
$f->check(in_array(Operation::PairStart, $f->registry->visible($ctx), true), 'Computer may pair');
$deny(fn () => $browser->computer($ctx, 'Again'));
// Someone who uses the app stays signed in, in the same view. A week without use, or a sign-out, still ends it.
$ends = fn (): int => strtotime($f->sql('SELECT deadline FROM login_session WHERE digest = ?', [hash('sha256', $login)])->fetchColumn());
$left = fn (string $time) => $f->sql("UPDATE login_session SET deadline = now() + interval '$time' WHERE digest = ?", [hash('sha256', $login)]);
$left('20 minutes');
$f->sql("UPDATE access_context SET expires_at = now() + interval '20 minutes' WHERE id = ?", [$ctx]);
$later = $browser->prolong($request, $ctx);
$f->check($later?->getValue() === $installed->getValue() && $later->getExpiresTime() === $ends() && $ends() > time() + 600000
    && $browser->authenticate($request, 'web') === $ctx
    && strtotime($f->sql('SELECT expires_at FROM access_context WHERE id = ?', [$ctx])->fetchColumn()) === $ends(), 'Used, so still open');
$f->check($browser->prolong($request, $ctx) === null, 'At most one change an hour');
$db->beginTransaction();
$left('-1 second');
$f->check($browser->prolong($request, $ctx) === null && $browser->authenticate($request, 'web') === null, 'An ended sign-in never comes back');
$left('20 minutes');
$f->sql('UPDATE login_session SET revoked_at = now() WHERE digest = ?', [hash('sha256', $login)]);
$f->check($browser->prolong($request, $ctx) === null && $browser->authenticate($request, 'web') === null, 'Nor a signed-out one');
$db->rollBack();
