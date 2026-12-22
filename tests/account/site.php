<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Http\AccountSite;
use Sowapps\SoHub\Http\HubSite;
use Sowapps\SoHub\Http\Web;
use Symfony\Component\HttpFoundation\Request;

$site = new AccountSite($store, $issuer);
$hub = new HubSite(new Web($f->registry, $browser, $browser->origin, accountOrigin: $issuer->origin), $browser);
$loginPage = $site->handle(Request::create('/sign-in'));
$f->check($loginPage->isSuccessful() && str_contains($loginPage->getContent(), 'current-password'), 'Sign-in form');
$authData = ['action' => 'login', 'email' => $email, 'password' => $password];
$f->check($site->handle(Request::create('/sign-in', 'POST', $authData))->getStatusCode() === 403, 'Origin required');
$response = $site->handle(Request::create('/sign-in', 'POST', $authData, server: ['HTTP_ORIGIN' => $issuer->origin]));
$cookieValue = $response->headers->getCookies()[0];
$jar = [$cookieValue->getName() => $cookieValue->getValue()];
foreach (['/home', '/people', '/password', '/people?add=1'] as $path) {
    $response = $site->handle(Request::create($path, cookies: $jar));
    $f->check($response->isSuccessful() && !str_contains($response->getContent(), 'mockup'), 'Account page '.$path);
}
$connected = $hub->handle($request);
$f->check($connected->isSuccessful() && str_contains($connected->getContent(), '/app/app.js'), 'Bound session opens app');
$deny(fn () => $accounts->person('invalid'));
