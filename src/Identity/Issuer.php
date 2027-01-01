<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Identity;

use PDO;
use Sowapps\SoHub\Infrastructure\Database;
use Sowapps\SoHub\Protocol\Fault;
use Symfony\Component\Uid\Uuid;

final readonly class Issuer
{
    private \OpenSSLAsymmetricKey $key;
    private string $kid;

    public function __construct(private Database $db, public string $origin, #[\SensitiveParameter] string $pem,
        public string $resource = '')
    {
        $key = openssl_pkey_get_private($pem);
        $details = $key ? openssl_pkey_get_details($key) : [];
        if (!isset($details['rsa']) || $details['bits'] < 2048 || !preg_match('~^https://[a-z0-9.-]+$~D', $origin)) {
            throw new \InvalidArgumentException('Invalid identity settings.');
        }
        $this->key = $key;
        $this->kid = hash('sha256', $details['key']);
    }

    public static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public function keys(): array
    {
        $key = openssl_pkey_get_details($this->key)['rsa'];
        return ['keys' => [['kid' => $this->kid, 'kty' => 'RSA', 'use' => 'sig', 'alg' => 'RS256',
            'n' => self::encode($key['n']), 'e' => self::encode($key['e'])]]];
    }

    public function discovery(): array
    {
        return ['issuer' => $this->origin, 'authorization_endpoint' => $this->origin.'/authorize',
            'token_endpoint' => $this->origin.'/token', 'jwks_uri' => $this->origin.'/keys',
            'userinfo_endpoint' => $this->origin.'/userinfo', 'revocation_endpoint' => $this->origin.'/revoke',
            'response_types_supported' => ['code'], 'subject_types_supported' => ['public'],
            'authorization_response_iss_parameter_supported' => true,
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'], 'token_endpoint_auth_methods_supported' => ['none'],
            'scopes_supported' => ['openid','mcp'], 'id_token_signing_alg_values_supported' => ['RS256']];
    }

    public function client(array $form): array
    {
        $assistant = ($form['scope'] ?? '') === 'mcp';
        if ($assistant && (!$this->resource || ($form['resource'] ?? '') !== $this->resource)) {
            throw Fault::invalid();
        }
        if (!Uuid::isValid($form['client_id'] ?? '') || ($form['response_type'] ?? '') !== 'code'
            || ($form['code_challenge_method'] ?? '') !== 'S256' || (!$assistant && ($form['scope'] ?? '') !== 'openid')
            || !preg_match('/^[a-zA-Z0-9_-]{43}$/D', $form['code_challenge'] ?? '')
            || !preg_match('/^[a-zA-Z0-9._~-]{1,512}$/D', $form['state'] ?? '')
            || (!$assistant && !preg_match('/^[a-zA-Z0-9._~-]{1,512}$/D', $form['nonce'] ?? ''))) {
            throw Fault::invalid();
        }
        $app = $this->db->run("SELECT * FROM relying_party WHERE id = ? AND enabled AND redirect_uri = ?
            FOR SHARE", [$form['client_id'], $form['redirect_uri'] ?? ''])
            ->fetch(PDO::FETCH_ASSOC) ?: throw Fault::invalid();
        if ($assistant !== ($app['kind'] === 'assistant')) {
            throw Fault::invalid();
        }
        return $app;
    }

    public function authorize(string $login, array $form, string $org, array $tools = [], ?string $peer = null,
        string $declaredName = ''): string
    {
        return $this->db->transaction(function () use ($login, $form, $org, $tools, $peer, $declaredName) {
            $app = $this->client($form);
            $user = (new Accounts($this->db))->person($login);
            $consent = null;
            if ($app['kind'] === 'assistant') {
                $consent = (new Delegations($this->db))->allow($user, $org, $app['id'], $this->resource, $tools, $peer);
                if ($declaredName !== '') {
                    (new AssistantLabel($this->db))->assign($user['actor_id'],$consent,$declaredName);
                }
            } else {
                $this->check($user['id'], $app['id'], $org);
            }
            $code = self::encode(random_bytes(32));
            $this->db->run("INSERT INTO authorization_code VALUES (?, ?, ?, ?, ?, ?, ?, now() + interval '1 minute', ?)",
                [hash('sha256', $code), $user['id'], $app['id'], $org, $app['redirect_uri'],
                    $form['code_challenge'], $form['nonce'] ?? '', $consent]);
            return $code;
        });
    }

    private function check(string $session, string $client, string $org): array
    {
        if (!Uuid::isValid($org)) {
            throw Fault::invalid();
        }
        return $this->db->run("SELECT s.actor_id, s.deadline, r.kind, r.redirect_uri FROM login_session s
            JOIN person_access p ON p.actor_id = s.actor_id AND p.usable
            JOIN app_permission a ON s.actor_id = a.actor_id
            JOIN relying_party r ON a.client_id = r.id AND r.enabled AND r.kind IN ('app','hub')
            JOIN membership m ON s.actor_id = m.actor_id AND m.enabled
            JOIN organization o ON m.organization_id = o.id AND o.enabled
            WHERE s.id = ? AND r.id = ? AND o.id = ? AND s.revoked_at IS NULL AND s.deadline > clock_timestamp()
            FOR SHARE", [$session, $client, $org])->fetch(PDO::FETCH_ASSOC) ?: throw Fault::denied();
    }

    public function exchange(array $form): array
    {
        $result = $this->db->transaction(function () use ($form) {
            $client = $form['client_id'] ?? '';
            if (!Uuid::isValid($client)) {
                throw Fault::invalid();
            }
            $type = $form['grant_type'] ?? '';
            if ($type === 'authorization_code') {
                $code = $this->db->run('SELECT * FROM authorization_code WHERE digest = ? AND client_id = ?
                    AND redirect_uri = ? AND deadline > clock_timestamp() FOR UPDATE',
                    [hash('sha256', $form['code'] ?? ''), $client, $form['redirect_uri'] ?? ''])->fetch(PDO::FETCH_ASSOC);
                $verifier = $form['code_verifier'] ?? '';
                if (!$code || !preg_match('/^[A-Za-z0-9._~-]{43,128}$/D', $verifier)
                    || !hash_equals($code['challenge'], self::encode(hash('sha256', $verifier, true)))) {
                    throw Fault::denied();
                }
                $this->db->run('DELETE FROM authorization_code WHERE digest = ?', [$code['digest']]);
                $org = $code['organization_id'];
                $session = $code['login_id'];
                $consent = $code['consent_id'];
                $user = $this->grantOwner($consent, $session, $client, $org, $form);
                if ($user['redirect_uri'] !== $code['redirect_uri']) {
                    throw Fault::denied();
                }
                $grant = $this->db->insert('INSERT INTO app_grant (id, login_id, client_id, organization_id, consent_id)
                    VALUES (:id, :session, :client, :org, :consent)', compact('session', 'client', 'org', 'consent'));
                if ($consent) (new AssistantRegistration($this->db))->activate($consent, $code['deadline']);
            } elseif ($type === 'refresh_token') {
                $digest = hash('sha256', $form['refresh_token'] ?? '');
                $old = $this->db->run("SELECT g.*, t.used_at FROM app_token t JOIN app_grant g ON g.id = t.grant_id
                    WHERE t.digest = ? AND t.kind = 'refresh' AND t.deadline > clock_timestamp()
                    AND g.client_id = ? AND g.revoked_at IS NULL FOR UPDATE", [$digest, $client])->fetch(PDO::FETCH_ASSOC);
                if (!$old) {
                    throw Fault::denied();
                }
                $grant = $old['id'];
                if ($old['used_at']) {
                    $this->db->run('UPDATE app_grant SET revoked_at = now() WHERE id = ?', [$grant]);
                    return null;
                }
                $org = $old['organization_id'];
                $consent = $old['consent_id'];
                $user = $this->grantOwner($consent, $old['login_id'], $client, $org, $form);
                $this->db->run('UPDATE app_token SET used_at = now() WHERE digest = ?', [$digest]);
            } else {
                throw Fault::invalid();
            }
            $ttl = min(300, strtotime($user['deadline']) - time());
            if ($ttl < 1) {
                throw Fault::denied();
            }
            $result = ['token_type' => 'Bearer', 'expires_in' => $ttl, 'scope' => $consent ? 'mcp' : 'openid'];
            foreach (['access' => gmdate('c', time() + $ttl), 'refresh' => $user['deadline']] as $kind => $deadline) {
                $token = self::encode(random_bytes(32));
                $this->db->run('INSERT INTO app_token (digest, grant_id, kind, deadline) VALUES (?, ?, ?, ?)',
                    [hash('sha256', $token), $grant, $kind, $deadline]);
                $result[$kind.'_token'] = $token;
            }
            if (isset($code) && !$consent) {
                $claims = ['iss' => $this->origin, 'aud' => $client, 'sub' => $user['actor_id'], 'organization' => $org,
                    'iat' => time(), 'exp' => time() + $ttl, 'nonce' => $code['nonce']];
                $header = ['typ' => 'JWT', 'alg' => 'RS256', 'kid' => $this->kid];
                $unsigned = self::encode(json_encode($header)).'.'.self::encode(json_encode($claims));
                if (!openssl_sign($unsigned, $signature, $this->key, OPENSSL_ALGO_SHA256)) {
                    throw Fault::unavailable();
                }
                $result['id_token'] = $unsigned.'.'.self::encode($signature);
            }
            return $result;
        });
        return $result ?? throw Fault::denied();
    }

    public function principal(string $token, ?string $audience = null): array
    {
        $row = $this->db->run("SELECT g.* FROM app_token t JOIN app_grant g ON t.grant_id = g.id
            WHERE t.digest = ? AND t.kind = 'access' AND t.deadline > clock_timestamp() AND g.revoked_at IS NULL FOR SHARE",
            [hash('sha256', $token)])->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['consent_id'] || ($audience !== null && $row['client_id'] !== $audience)) {
            throw Fault::denied();
        }
        return $row + $this->check($row['login_id'], $row['client_id'], $row['organization_id']);
    }

    /** The same audience and scope apply after rotation, even without browser cookies. */
    private function grantOwner(?string $consent, string $login, string $client, string $org, array $form): array
    {
        if ($consent === null) {
            return $this->check($login, $client, $org);
        }
        if (!$this->resource || ($form['resource'] ?? null) !== $this->resource
            || (array_key_exists('scope', $form) && $form['scope'] !== 'mcp')) {
            throw Fault::denied();
        }
        return (new Delegations($this->db))->check($consent, $login, $client, $org, $this->resource,
            $form['grant_type'] === 'refresh_token');
    }

    public function revoke(string $client, string $token): void
    {
        $this->db->run('UPDATE app_grant SET revoked_at = now() WHERE client_id = ?
            AND id = (SELECT grant_id FROM app_token WHERE digest = ?)', [$client, hash('sha256', $token)]);
    }
}
