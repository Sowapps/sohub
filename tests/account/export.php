<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Identity\PersonalData;
use Symfony\Component\HttpFoundation\Request;

$deny(fn () => (new PersonalData($store))->export('unrecognized'));
$export = $site->handle(Request::create('/home', 'POST', ['action' => 'export', 'actor' => $sam,
    'account_view' => $accounts->person($login)['id']],
    $loginJar, server: ['HTTP_ORIGIN' => $provider->origin]));
$raw = $export->getContent();
$archive = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
$f->check($archive['profile']['actor_id'] === $admin && count($archive['devices']) === 2, 'Only the current account');
$f->check($export->headers->has('Content-Disposition') && $export->headers->hasCacheControlDirective('no-store'),
    'Private download');
foreach ([$sam, 'sam@example.org', $password, $login, $result['access_token'], $result['refresh_token']] as $excluded) {
    $f->check(!str_contains($raw, $excluded), 'No third-party identity or credential');
}
