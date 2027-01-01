<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Identity\Delegations;
use Sowapps\SoHub\Identity\Issuer;
use Sowapps\SoHub\Http\AccountSite;
use Sowapps\SoHub\Infrastructure\BearerIdentity;
use Sowapps\SoHub\Infrastructure\McpSessions;
use Sowapps\SoHub\Protocol\Operation;
use Symfony\Component\HttpFoundation\Request;

$otherOrg = $f->id('another-organization');
$store->transaction(function () use ($f, $admin, $otherOrg, $client, $accounts, $login) {
    $f->sql('INSERT INTO organization (id) VALUES (?)', [$otherOrg]);
    $f->sql('INSERT INTO membership (organization_id, actor_id) VALUES (?,?)', [$otherOrg,$admin]);
    $f->sql('INSERT INTO organization_administrator VALUES (?,?)', [$otherOrg,$admin]);
});
$secondStart = $browser->start();
parse_str(parse_url($secondStart->getTargetUrl(), PHP_URL_QUERY), $flow);
$secondCode = $issuer->authorize($login, $flow, $otherOrg);
$secondCookie = $secondStart->headers->getCookies()[0];
$secondFinish = $browser->finish(Request::create($redirect, 'GET', ['code' => $secondCode, 'state' => $flow['state']],
    [$secondCookie->getName() => $secondCookie->getValue()]));
$secondRequest = Request::create('/', cookies: ['__Host-sohub' => $secondFinish->headers->getCookies()[0]->getValue()]);
$secondView = $browser->authenticate($secondRequest, 'web');
$browser->computer($secondView, 'Other office');
$resource = 'https://mcp.example.org/mcp';
$assistant = $f->id('assistant');
$callbackUrl = 'https://assistant.example.org/callback';
$f->sql("INSERT INTO relying_party VALUES (?, 'Claude', ?, 'assistant', true)", [$assistant, $callbackUrl]);
$provider = new Issuer($store, 'https://account.example.org', $pem, $resource);
$site = new AccountSite($store, $provider);
$authorize = ['client_id' => $assistant, 'resource' => $resource, 'scope' => 'mcp', 'redirect_uri' => $callbackUrl] + $form;
$consentUrl = '/authorize?'.http_build_query($authorize);
$loginJar = ['__Host-account' => $login];
$allow = fn ($fields) => $site->handle(Request::create($consentUrl, 'POST',
    $fields + ['account_view' => $accounts->person($login)['id']], $loginJar,
    server: ['HTTP_ORIGIN' => $provider->origin]));
$f->check(str_contains($site->handle(Request::create($consentUrl, cookies:$loginJar))->getContent(), 'page-allow'), 'Consent page');
$f->check($allow(['action' => 'allow', 'account_view' => $f->id('stale')])->getStatusCode() === 403, 'Stale consent form');
$f->check(str_contains($allow(['action' => 'refuse'])->headers->get('Location'), 'access_denied'), 'Explicit refusal');
$deny(fn () => $provider->authorize($login, $authorize, $org, ['installation']));
$deny(fn () => $provider->authorize($login, $authorize, $f->id('unrelated'), ['devices']));
$deny(fn () => $provider->authorize($login, ['resource' => 'other'] + $authorize, $org, ['devices']));
$sessions = new McpSessions($store);
$bearer = new BearerIdentity($store, $resource);
$delegations = new Delegations($store);
require __DIR__.'/assistant-refresh.php';
foreach ([$org => 'Office', $otherOrg => 'Other office'] as $organization => $expected) {
    $approval = $allow(['action' => 'allow', 'tools' => ['devices'], 'organization' => $organization]);
    parse_str(parse_url($approval->headers->get('Location'), PHP_URL_QUERY), $answer);
    $input = ['code' => $answer['code'], 'resource' => $resource, 'client_id' => $assistant,
        'redirect_uri' => $callbackUrl] + $exchange;
    $deny(fn () => $provider->exchange(['resource' => 'https://wrong.example.org'] + $input));
    $result = $provider->exchange($input);
    $f->check(!isset($result['id_token']) && $result['scope'] === 'mcp', 'Only delegated access');
    $deny(fn () => $provider->principal($result['access_token']));
    $req = Request::create('/mcp', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$result['access_token']]);
    $f->check(!$bearer->authenticate($req, 'api'), 'No API token');
    $id = $bearer->authenticate($req, 'mcp');
    $context = $f->registry->view($id);
    $f->check($context->represented === $admin && $context->actor !== $admin && $context->organization === $organization
        && $context->operations === [Operation::Devices], 'One person and organization, selected operation only');
    $items = $f->registry->call($id, Operation::Devices, (object) [])->result['items'];
    $f->check(array_column($items, 'name') === [$expected], 'Isolated device list');
    $handle = $sessions->open($id);
    $f->check($sessions->resume($id, $handle, true), 'MCP connection active');
    $opened[$organization] = [$id, $handle, $context->delegation, $req];
}
$f->check(count($delegations->listing($admin)) === 2, 'Separate grants visible');
[$first, $live, $grant, $req] = $opened[$org];
$delegations->withdraw($login, $grant);
$f->check(!$bearer->authenticate($req, 'mcp') && !$sessions->resume($first, $live, false), 'Active connection terminated');
$f->check($sessions->resume($id, $handle, false) && count($delegations->listing($admin)) === 1, 'Other connection preserved');
$f->sql("DELETE FROM allowed_operation WHERE context_id = ? AND operation = 'devices.list'", [$secondView]);
$deny(fn () => $f->registry->call($id, Operation::Devices, (object) []));
$deny(fn () => $provider->exchange(['grant_type' => 'refresh_token', 'resource' => $resource,
    'refresh_token' => $result['refresh_token'], 'client_id' => $assistant]));
