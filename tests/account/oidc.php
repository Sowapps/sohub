<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Identity\Issuer;

$private = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
openssl_pkey_export($private, $pem);
$issuer = new Issuer($store, 'https://account.example.org', $pem);
$client = $f->id('hub');
$redirect = 'https://hub.example.org/callback';
$f->sql("INSERT INTO relying_party VALUES (?, 'SoHub', ?, 'hub', true)", [$client, $redirect]);
$verifier = Issuer::encode(random_bytes(32));
$form = ['client_id' => $client, 'scope' => 'openid', 'response_type' => 'code', 'state' => 'expected',
    'nonce' => 'nonce', 'redirect_uri' => $redirect, 'code_challenge_method' => 'S256',
    'code_challenge' => Issuer::encode(hash('sha256', $verifier, true))];
$deny(fn () => $issuer->authorize($login, $form, $org));
$f->sql('INSERT INTO app_permission VALUES (?, ?)', [$admin, $client]);
$deny(fn () => $issuer->authorize($login, ['redirect_uri' => $redirect.'/wrong'] + $form, $org));
$deny(fn () => $issuer->authorize($login, ['code_challenge_method' => 'plain'] + $form, $org));
$deny(fn () => $issuer->authorize($login, $form, $f->id('elsewhere')));
$exchange = ['code' => $issuer->authorize($login, $form, $org), 'grant_type' => 'authorization_code',
    'client_id' => $client, 'redirect_uri' => $redirect, 'code_verifier' => $verifier];
$deny(fn () => $issuer->exchange(['code_verifier' => strrev($verifier)] + $exchange));
$tokens = $issuer->exchange($exchange);
$deny(fn () => $issuer->exchange($exchange));
$deny(fn () => $issuer->principal($tokens['access_token'], $f->id('another')));
$f->check($issuer->principal($tokens['access_token'], $client)['actor_id'] === $admin, 'Audience bound');
[$head, $body, $sig] = explode('.', $tokens['id_token']);
$f->check(openssl_verify($head.'.'.$body, base64_decode(strtr($sig, '-_', '+/')),
    openssl_pkey_get_details($private)['key'], OPENSSL_ALGO_SHA256) === 1, 'Valid signature');
$claims = json_decode(base64_decode(strtr($body, '-_', '+/')), true);
$f->check($claims['aud'] === $client && $claims['nonce'] === 'nonce' && $claims['sub'] === $admin, 'OIDC claims');
$refresh = ['grant_type' => 'refresh_token', 'client_id' => $client, 'refresh_token' => $tokens['refresh_token']];
$rotated = $issuer->exchange($refresh);
$deny(fn () => $issuer->exchange($refresh));
$deny(fn () => $issuer->principal($rotated['access_token']));
$tokens = $issuer->exchange(['code' => $issuer->authorize($login, $form, $org)] + $exchange);
$f->sql('DELETE FROM app_permission WHERE actor_id = ?', [$admin]);
$deny(fn () => $issuer->exchange(['refresh_token' => $tokens['refresh_token']] + $refresh));
$f->sql('INSERT INTO app_permission VALUES (?, ?)', [$admin, $client]);
$issuer->revoke($client, $tokens['refresh_token']);
$deny(fn () => $issuer->principal($tokens['access_token']));
