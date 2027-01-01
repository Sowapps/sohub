<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Symfony\Component\HttpFoundation\Request;

// The user consents in the browser. The cloud client exchanges and rotates without any cookies.
(static function () use ($f, $site, $provider, $authorize, $allow, $exchange, $assistant, $resource, $org, $bearer) {
    $metadata = $provider->discovery();
    $f->check($metadata['authorization_response_iss_parameter_supported'] === true, 'Issuer identification');
    $callback = static function (string $choice) use ($f, $metadata, $authorize, $org, $allow): array {
        $response = $allow(['action' => $choice, 'tools' => ['devices'], 'organization' => $org]);
        $url = $response->headers->get('Location');
        parse_str(parse_url($url, PHP_URL_QUERY), $params);
        $f->check(strtok($url, '?') === $authorize['redirect_uri']
            && $params['iss'] === $metadata['issuer'] && $params['state'] === $authorize['state'], 'Exact callback issuer and state');
        return $params;
    };
    $f->check($callback('refuse')['error'] === 'access_denied', 'Refusal returns to the same issuer-bound flow');
    $code = $callback('allow')['code'];
    $input = ['code' => $code, 'client_id' => $assistant, 'resource' => $resource,
        'redirect_uri' => $authorize['redirect_uri']] + $exchange;
    $token = static function (array $fields, int $status = 200) use ($site, $f): array {
        $response = $site->handle(Request::create('/token', 'POST', $fields));
        $f->check($response->getStatusCode() === $status && $response->headers->hasCacheControlDirective('no-store'),
            'Expected private token response '.$status);
        return json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    };
    $token(['redirect_uri' => $input['redirect_uri'].'/wrong'] + $input, 400);
    $token(['code_verifier' => str_repeat('x', 43)] + $input, 400);
    $issued = $token($input);
    $token($input, 400);
    $refresh = ['client_id' => $assistant, 'resource' => $resource,
        'grant_type' => 'refresh_token', 'refresh_token' => $issued['refresh_token']];
    $token(['scope' => 'openid'] + $refresh, 400);
    $token(['resource' => 'https://other.example.org/mcp'] + $refresh, 400);
    $token(['client_id' => $f->id('another-client')] + $refresh, 400);
    $renewed = $token(['scope' => 'mcp'] + $refresh);
    $f->check($renewed['scope'] === 'mcp' && $renewed['access_token'] !== $issued['access_token']
        && $renewed['refresh_token'] !== $issued['refresh_token'], 'Both tokens rotate within the original scope');
    $who = static fn ($value) => $bearer->authenticate(Request::create('/mcp',
        server: ['HTTP_AUTHORIZATION' => 'Bearer '.$value]), 'mcp');
    $id = $who($renewed['access_token']);
    $f->check($id && $id === $who($issued['access_token']), 'Rotation preserved the authority');
    $bound = Request::create('/mcp', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$renewed['access_token']]);
    $bound->headers->set('X-SoHub-Assistant-Client', $assistant);
    $f->check($bearer->authenticate($bound, 'mcp') === $id, 'Expected private connector');
    foreach ([$f->id('another-client'), [$assistant, $assistant], ''] as $wrong) {
        $bound->headers->set('X-SoHub-Assistant-Client', $wrong);
        $f->check(!$bearer->authenticate($bound, 'mcp'), 'No cross-connector or ambiguous bearer');
    }
    $token($refresh, 400);
    $f->check(!$who($renewed['access_token']), 'Replay retired the grant');
    $token(['refresh_token' => $renewed['refresh_token']] + $refresh, 400);
})();
