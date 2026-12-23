<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Identity\PasswordStep;
use Symfony\Component\HttpFoundation\Request;

$other = $accounts->signIn('sam@example.org', strrev($password), 'local');
$deny(fn () => $accounts->resetPassword($other, $admin));
$deny(fn () => $accounts->resetPassword($previous, $admin));
$adminView = $accounts->person($previous);
$resetPath = '/people?person='.$sam;
$reset = static fn (string $target) => $site->handle(Request::create($resetPath, 'POST', [
    'action' => 'reset', 'target' => $target, 'account_view' => $adminView['id'],
], ['__Host-account' => $previous], server: ['HTTP_ORIGIN' => $issuer->origin]));
$f->check(!str_contains($reset($admin)->getContent(), 'Shown only here'), 'Wrong form target');
$screen = $reset($sam);
$f->check($screen->isSuccessful() && preg_match('/readonly value="([a-f0-9]{32})"/', $screen->getContent(), $capture),
    'Temporary password shown to issuer');
$deny(fn () => $accounts->person($other));
$secret = $capture[1];
$postLogin = static fn (array $fields) => $site->handle(Request::create('/sign-in', 'POST',
    $fields + ['email' => 'sam@example.org', 'password' => $secret], server: ['HTTP_ORIGIN' => $issuer->origin]));
$choice = $postLogin(['action' => 'login']);
$f->check(str_contains($choice->getContent(), 'name="confirmation"') && !$choice->headers->getCookies()
    && !str_contains($choice->getContent(), $secret), 'No session or echoed temporary password');
$f->check($accounts->signIn('sam@example.org', $secret, 'local', '', $secret) === PasswordStep::Invalid, 'No reuse');
$next = bin2hex(random_bytes(26));
$replace = ['action' => 'replace', 'new' => $next];
$f->check(!$postLogin($replace + ['confirmation' => 'mismatch'])->headers->getCookies(), 'Confirmation required');
$changed = $postLogin($replace + ['confirmation' => $next]);
$f->check($changed->isRedirect('/home') && count($changed->headers->getCookies()) === 1, 'Sign in after replacement');
$f->check(!$accounts->signIn('sam@example.org', $secret, 'local') && is_string($accounts->signIn('sam@example.org', $next, 'local')),
    'Temporary password consumed');
$expired = $accounts->resetPassword($previous, $sam);
$f->sql("UPDATE account SET temporary_until = now() - interval '1 minute' WHERE actor_id = ?", [$sam]);
$f->check(!$accounts->signIn('sam@example.org', $expired, 'local'), 'Temporary password expired');
