<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Identity;

use PDO;
use Sowapps\SoHub\Http\IdentityProvider;
use Sowapps\SoHub\Infrastructure\Database;
use Sowapps\SoHub\Protocol\Fault;
use Sowapps\SoHub\Protocol\Operation;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Uid\Uuid;

final readonly class Browser implements IdentityProvider
{
    public const string COOKIE = '__Host-sohub';
    private const string DEVICE = '__Host-sohub-device';
    private const string FLOW = '__Host-flow';

    public function __construct(private Database $db, private Issuer $issuer, public string $origin, private string $client)
    {
        if (!preg_match('~^https://[a-z0-9.-]+$~D', $origin) || $origin === $issuer->origin) {
            throw new \InvalidArgumentException('Distinct application and identity origins required.');
        }
    }

    public static function cookie(string $name, string $value): Cookie
    {
        return Cookie::create($name, $value, secure: true, httpOnly: true, sameSite: Cookie::SAMESITE_LAX);
    }

    public function authenticate(Request $request, string $audience): ?string
    {
        if ($audience !== 'web' || !$request->cookies->has(self::COOKIE)) {
            return null;
        }
        return $this->db->run('SELECT w.context_id FROM web_login w JOIN login_session s ON w.login_id = s.id
            JOIN access_context c ON c.id = w.context_id JOIN app_permission p ON p.actor_id = c.actor_id AND p.client_id = c.client_id
            JOIN relying_party r ON r.id = p.client_id AND r.enabled
            WHERE w.digest = ? AND s.revoked_at IS NULL AND s.deadline > clock_timestamp()
            AND c.revoked_at IS NULL AND c.expires_at > clock_timestamp() AND r.id = ?',
            [hash('sha256', $request->cookies->get(self::COOKIE)), $this->client])->fetchColumn() ?: null;
    }

    /** The same view stays open while it is used, so that a conversation, a draft and a queue never change hands. */
    public function prolong(Request $request, string $context): ?Cookie
    {
        $secret = $request->cookies->get(self::COOKIE, '');
        $end = Accounts::prolong($this->db, $secret, $context);
        return $end ? self::cookie(self::COOKIE, $secret)->withExpires($end) : null;
    }

    public function start(): RedirectResponse
    {
        $secret = bin2hex(random_bytes(32));
        $state = bin2hex(random_bytes(32));
        $nonce = bin2hex(random_bytes(32));
        $verifier = Issuer::encode(random_bytes(32));
        $this->db->run("INSERT INTO web_challenge VALUES (?, ?, ?, ?, now() + interval '10 minutes')",
            [hash('sha256', $secret), $state, $verifier, $nonce]);
        $url = $this->issuer->origin.'/authorize?'.http_build_query(['client_id' => $this->client,
            'scope' => 'openid', 'response_type' => 'code', 'state' => $state, 'nonce' => $nonce,
            'redirect_uri' => $this->origin.'/callback', 'code_challenge_method' => 'S256',
            'code_challenge' => Issuer::encode(hash('sha256', $verifier, true))]);
        $response = new RedirectResponse($url);
        $response->headers->setCookie(self::cookie(self::FLOW, $secret));
        return $response;
    }

    public function finish(Request $request): RedirectResponse
    {
        $flow = $this->db->run('DELETE FROM web_challenge WHERE digest = ? AND state = ?
            AND deadline > clock_timestamp() RETURNING *', [hash('sha256', $request->cookies->get(self::FLOW, '')),
            $request->query->get('state')])->fetch(PDO::FETCH_ASSOC);
        if (!$flow) {
            throw Fault::denied();
        }
        $tokens = $this->issuer->exchange(['client_id' => $this->client, 'grant_type' => 'authorization_code',
            'code' => $request->query->get('code'), 'code_verifier' => $flow['verifier'],
            'redirect_uri' => $this->origin.'/callback']);
        // The entire exchange is in-process. No client-supplied ID token is trusted.
        $claims = json_decode(base64_decode(strtr(explode('.', $tokens['id_token'])[1], '-_', '+/')), true);
        if (!hash_equals($flow['nonce'], $claims['nonce'])) {
            throw Fault::denied();
        }
        $secret = bin2hex(random_bytes(32));
        $device = $request->cookies->get(self::DEVICE, '');
        if (!preg_match('/^[a-f0-9]{64}$/D', $device)) {
            $device = bin2hex(random_bytes(32));
        }
        $expires = $this->db->transaction(function () use ($secret, $tokens, $device) {
            $grant = $this->issuer->principal($tokens['access_token'], $this->client);
            if ($grant['kind'] !== 'hub') {
                throw Fault::denied();
            }
            $org = $grant['organization_id'];
            $actor = $grant['actor_id'];
            $session = $grant['login_id'];
            $budget = $this->db->insert('INSERT INTO request_budget (id, capacity, window_seconds) VALUES (:id, 180, 60)', []);
            $ctx = $this->db->insert("INSERT INTO access_context (id, organization_id, actor_id, client_id,
                session_id, channel, expires_at, budget_id) VALUES (:id, :org, :actor, :client, :session, 'web', :until, :budget)",
                compact('org','actor','session','budget') + ['client' => $this->client, 'until' => $grant['deadline']]);
            $hash = hash('sha256', $device);
            $this->db->run('INSERT INTO web_login VALUES (?, ?, ?, ?)', [hash('sha256', $secret), $session, $ctx, $hash]);
            if (!$this->resume($hash, $ctx, $org, $actor)) {
                $this->grant($ctx, [Operation::PairOffer]);
            }
            return strtotime($grant['deadline']);
        });
        $result = new RedirectResponse($this->origin.'/app/');
        $result->headers->setCookie(self::cookie(self::COOKIE, $secret)->withExpires($expires));
        $result->headers->setCookie(self::cookie(self::FLOW, ''));
        $result->headers->setCookie(self::cookie(self::DEVICE, $device)->withExpires(time() + 31536000));
        return $result;
    }

    private function grant(string $context, array $rights): void
    {
        foreach ($rights as $op) {
            $this->db->run('INSERT INTO allowed_operation VALUES (?, ?, ?) ON CONFLICT DO NOTHING',
                [$context, $op->operation(), $op->major()]);
        }
    }

    public function connection(string $context, string $offer, ?string &$contact = null): ?string
    {
        return \Sowapps\SoHub\Infrastructure\LocalEnrollment::connection($this->db,$context,$offer,$contact);
    }

    public function workspace(string $context): array
    {
        return $this->db->run('SELECT n.name AS organization, d.name AS device
            FROM access_context c LEFT JOIN organization_name n ON n.organization_id = c.organization_id
            LEFT JOIN contact_point p ON p.organization_id = c.organization_id AND p.id = c.source_id
            LEFT JOIN device d ON d.id = p.device_id AND d.organization_id = c.organization_id
            WHERE c.id = ?', [$context])->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    public function canInitialize(string $context): bool
    {
        return (bool) $this->db->run('SELECT 1 FROM access_context c JOIN web_login w ON c.id = w.context_id
            WHERE c.id = ? AND c.source_id IS NULL AND NOT EXISTS (SELECT 1 FROM device d
                WHERE d.organization_id = c.organization_id AND d.owner_id = c.actor_id AND d.revoked_at IS NULL)',
            [$context])->fetchColumn();
    }

    private function resume(string $hash, string $context, string $org, string $actor): bool
    {
        $old = $this->db->run('SELECT c.id, p.device_id, p.id AS source, c.channel
            FROM web_login w JOIN access_context c ON c.id = w.context_id JOIN contact_point p ON p.id = c.source_id
            JOIN device d ON d.id = p.device_id
            WHERE w.device_hash = ? AND c.organization_id = ? AND c.actor_id = ? AND d.owner_id = ?
            AND p.actor_id = c.actor_id AND c.client_id = ?
            AND p.ended_at IS NULL AND d.revoked_at IS NULL ORDER BY c.expires_at DESC LIMIT 1 FOR SHARE',
            [$hash, $org, $actor, $actor, $this->client])->fetch(PDO::FETCH_ASSOC);
        if (!$old) {
            return false;
        }
        $this->db->run('UPDATE access_context SET source_id = ?, channel = ? WHERE id = ?',
            [$old['source'], $old['channel'], $context]);
        $this->db->run('INSERT INTO allowed_device VALUES (?,?,?)', [$org,$context,$old['device_id']]);
        // A new SSO round trip can replace the web view while the original is still active.
        // Never import grants from a revoked view or another browser of the same person.
        $this->db->run('INSERT INTO allowed_device
            SELECT g.organization_id, ?, g.device_id FROM allowed_device g
            JOIN access_context c ON c.id = g.context_id JOIN device d ON d.id = g.device_id
            WHERE g.context_id = ? AND c.revoked_at IS NULL AND c.expires_at > clock_timestamp()
            AND d.revoked_at IS NULL ON CONFLICT DO NOTHING', [$context, $old['id']]);
        $this->db->run('INSERT INTO allowed_contact
            SELECT g.organization_id, ?, g.contact_id FROM allowed_contact g
            JOIN access_context c ON c.id = g.context_id JOIN contact_point p ON p.id = g.contact_id
            JOIN device d ON d.id = p.device_id
            WHERE g.context_id = ? AND c.revoked_at IS NULL AND c.expires_at > clock_timestamp()
            AND d.revoked_at IS NULL AND p.ended_at IS NULL', [$context, $old['id']]);
        \Sowapps\SoHub\Infrastructure\SessionWindow::restore($this->db, $old['id'], $context);
        (new AssistantRegistration($this->db))->restore($context);
        $this->db->run('INSERT INTO allowed_operation SELECT ?, operation, major FROM allowed_operation
            WHERE context_id = ?', [$context, $old['id']]);
        return true;
    }

    public function computer(string $context, string $name): void
    {
        $this->db->transaction(function () use ($context, $name) {
            $caller = (new \Sowapps\SoHub\Infrastructure\CurrentAccess($this->db))->current($context);
            $org = $caller->organization;
            $actor = $caller->actor;
            $this->db->run('SELECT 1 FROM membership WHERE organization_id = ? AND actor_id = ? FOR UPDATE', [$org,$actor]);
            if (trim($name) === '' || strlen($name) > 100 || $caller->source || $caller->channel !== 'web'
                || !$this->db->run('SELECT 1 FROM web_login WHERE context_id = ?', [$context])->fetchColumn()
                || $this->db->run('SELECT 1 FROM device WHERE organization_id = ? AND owner_id = ? AND revoked_at IS NULL',
                    [$org,$actor])->fetchColumn()) {
                throw Fault::denied();
            }
            $device = $this->db->insert('INSERT INTO device (id, organization_id, owner_id, name) VALUES (:id,:org,:actor,:name)',
                compact('org','actor','name'));
            $point = $this->db->insert(<<<'SQL'
                INSERT INTO contact_point (id, organization_id, actor_id, device_id, name, instance_id, capabilities)
                VALUES (:id,:org,:actor,:device,:name,:instance,'["text.receive.v1","text.reply.v1"]')
                SQL, compact('org','actor','name','device') + ['instance' => (string) Uuid::v7()]);
            $this->db->run('UPDATE access_context SET source_id = ? WHERE id = ?', [$point,$context]);
            $this->db->run('INSERT INTO allowed_device VALUES (?,?,?)', [$org,$context,$device]);
            $this->grant($context, [Operation::Devices, Operation::Contacts, Operation::Send, Operation::History,
                Operation::Message, Operation::Inbox, Operation::Receive, Operation::Preferences, Operation::Configure, Operation::PairStart, Operation::PairReview,
                Operation::PairConfirm, Operation::Members, Operation::Membership, Operation::Role, Operation::Locks,
                Operation::SetLocks, Operation::RemoveDevice, Operation::Enroll, Operation::Tokens, Operation::IssueToken,
                Operation::WithdrawToken]);
        });
    }
}
