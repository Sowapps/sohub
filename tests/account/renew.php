<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Identity\Browser;
use Symfony\Component\HttpFoundation\Request;

$second = $accounts->signIn($email, $password, 'local');
// Uses the sites and the signed-in view of site.php. Everything is rolled back.
$db->beginTransaction();
$renew = static fn (string $secret, string $view, string $origin) => $site->handle(Request::create('/renew', 'POST',
    cookies: ['__Host-account' => $secret], server: ['HTTP_ORIGIN' => $origin, 'CONTENT_TYPE' => 'text/plain'],
    content: $view));
$view = $browser->authenticate($request, 'web');
$deadline = static fn (): string => $f->sql('SELECT deadline FROM login_session WHERE digest = ?',
    [hash('sha256', $login)])->fetchColumn();
$before = $deadline();
$renewed = $renew($login, $view, $browser->origin);
$kept = $renewed->headers->getCookies()[0] ?? null;
$f->check($renewed->getStatusCode() === 204 && $kept?->getName() === '__Host-account' && $kept->getValue() === $login
    && $kept->getExpiresTime() === strtotime($before) && $kept->getDomain() === null && $kept->isSecure()
    && $kept->isHttpOnly() && $deadline() === $before
    && $renewed->headers->get('Access-Control-Allow-Origin') === $browser->origin, 'A use keeps the account cookie');
$refused = static fn ($response) => $response->getStatusCode() === 403 && !$response->headers->getCookies()
    && !$response->headers->has('Access-Control-Allow-Origin');
$f->check($refused($renew($login, $view, 'https://other.example.org')), 'No other origin');
$f->check($refused($renew($login, $view, $issuer->origin)), 'Not even the account origin');
$f->check($refused($renew('', $view, $browser->origin)), 'No account cookie, none created');
$f->check($refused($renew($second, $view, $browser->origin)), 'Only the sign-in the view came from');

// Signing out another device stays on the account site. Signing out this one passes through the application.
$session = static fn (string $secret): string => $accounts->person($secret)['id'];
$signOut = static fn (string $id) => $site->handle(Request::create('/home', 'POST',
    ['action' => 'logout', 'account_view' => $session($login), 'session' => $id],
    ['__Host-account' => $login], server: ['HTTP_ORIGIN' => $issuer->origin]));
$home = $site->handle(Request::create('/home', cookies: ['__Host-account' => $login]));
$f->check(str_ends_with($home->headers->get('Content-Security-Policy'), "form-action 'self' ".$browser->origin),
    'The sign-out redirect is allowed');
$away = static fn (array $cookies) => $hub->handle(Request::create($browser->origin.'/app/signed-out', cookies: $cookies));
$open = [Browser::COOKIE => $request->cookies->get(Browser::COOKIE)];
$f->check($away($open)->isRedirect($issuer->origin.'/home'), 'A signed-in view keeps its list');
$f->check($signOut($session($second))->isRedirect('/home'), 'Another sign-out stays here');
$f->check($signOut($session($login))->isRedirect($browser->origin.'/app/signed-out'), 'Own sign-out clears the app');
$cleared = $away($open);
$f->check($cleared->getStatusCode() === 200 && str_contains($cleared->getContent(), '/app/signed-out.js')
    && str_contains($cleared->getContent(), 'data-return="'.$issuer->origin.'/home"'), 'The list is forgotten');
$f->check($refused($renew($login, $view, $browser->origin)), 'A signed-out cookie never comes back');
$openedAfterLogout = $hub->handle(Request::create($browser->origin.'/app/', cookies: $open,
    server: ['HTTP_SEC_FETCH_MODE' => 'navigate']));
$f->check($openedAfterLogout->getStatusCode() === 200 && str_contains($openedAfterLogout->getContent(), '/app/signed-out.js')
    && $openedAfterLogout->headers->getCookies()[0]->getExpiresTime() === 1, 'A sign-out from elsewhere clears on opening');
$f->check($hub->handle(Request::create($browser->origin.'/app/',
    server: ['HTTP_SEC_FETCH_MODE' => 'navigate']))->isRedirect(), 'Then the usual sign-in');
$db->rollBack();

// The workspace and expiry boundaries still hold for a live sign-in.
foreach (['UPDATE membership SET enabled = false' => 'Disabled member',
    "UPDATE access_context SET expires_at = now() - interval '1 second'" => 'Ended view'] as $change => $case) {
    $db->beginTransaction();
    $f->sql($change);
    $f->check($refused($renew($login, $view, $browser->origin)), $case);
    $db->rollBack();
}
