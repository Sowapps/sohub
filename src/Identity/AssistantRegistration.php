<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Identity;

use PDO;
use Sowapps\SoHub\Infrastructure\{CurrentAccess, Database, SessionWindow};
use Sowapps\SoHub\Protocol\Fault;
use Symfony\Component\Uid\Uuid;

final readonly class AssistantRegistration
{
    public function __construct(private Database $db) {}

    /** One dedicated client, pinned to the existing owner and source of a named test peer. */
    public function register(string $callback, string $organization, string $phone, string $peer): string
    {
        if (!preg_match('~^https://chatgpt\.com/(?:connector/oauth/[a-zA-Z0-9_-]+|connector_platform_oauth_redirect)$~D', $callback)
            || !Uuid::isValid($organization) || !Uuid::isValid($phone) || !Uuid::isValid($peer)) {
            throw Fault::invalid();
        }
        return $this->db->transaction(function () use ($callback, $organization, $phone, $peer) {
            $owner = $this->peer($organization, $phone, $peer)['actor_id'] ?? throw Fault::denied();
            $client = $this->db->insert("INSERT INTO relying_party (id,name,redirect_uri,kind)
                VALUES (:id,'ChatGPT',:callback,'assistant')", ['callback' => $callback]);
            $this->db->run('INSERT INTO assistant_registration VALUES (?,?,?,?,?)',
                [$client, $organization, $owner, $phone, $peer]);
            return $client;
        });
    }

    /** Installation-only observation. A missing heartbeat does not mean the session ended. */
    public function peerStatus(string $client): array
    {
        if (!Uuid::isValid($client)) throw Fault::invalid();
        return $this->db->run('SELECT r.peer_id, p.ended_at IS NOT NULL AS ended
            FROM assistant_registration r JOIN contact_point p ON p.id=r.peer_id
            WHERE r.client_id=?', [$client])->fetch(PDO::FETCH_ASSOC) ?: throw Fault::denied();
    }

    /** Change only the offer for future consents. No existing pair follows a replacement. */
    public function replacePeer(string $client, string $retired, string $candidate): void
    {
        if (!Uuid::isValid($client) || !Uuid::isValid($retired) || !Uuid::isValid($candidate)) {
            throw Fault::invalid();
        }
        $this->db->transaction(function () use ($client, $retired, $candidate) {
            $row = $this->db->run('SELECT r.* FROM assistant_registration r
                JOIN relying_party app ON app.id=r.client_id AND app.enabled
                JOIN contact_point p ON p.id=r.peer_id AND p.ended_at IS NOT NULL
                WHERE r.client_id=? AND r.peer_id=? FOR UPDATE OF r FOR SHARE OF p, app',
                [$client, $retired])->fetch(PDO::FETCH_ASSOC) ?: throw Fault::denied();
            // Read after locking the registration, shared by consent and code redemption.
            $blocked = $this->db->run('SELECT 1 FROM assistant_channel ch
                LEFT JOIN authorization_code code ON code.consent_id=ch.consent_id
                LEFT JOIN agent_dialogue d ON d.id=ch.dialogue_id
                WHERE ch.client_id=? AND ch.peer_allowed AND (code.deadline>clock_timestamp()
                    OR (d.id IS NOT NULL AND d.revoked_at IS NULL))', [$client])->fetchColumn();
            if ($blocked) throw Fault::denied();
            $peer = $this->peer($row['organization_id'], $row['phone_id'], $candidate);
            if (($peer['actor_id'] ?? null) !== $row['owner_id']) throw Fault::denied();
            $this->db->run('UPDATE assistant_registration SET peer_id=? WHERE client_id=?', [$candidate,$client]);
        });
    }

    /** A reserved client must never fall back to ordinary directory consent. */
    public function offer(string $client, string $actor): ?array
    {
        $row = $this->db->run('SELECT * FROM assistant_registration WHERE client_id=? FOR SHARE', [$client])
            ->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;
        if ($row['owner_id'] !== $actor) throw Fault::denied();
        $phone = $this->db->run('SELECT id, budget_id FROM assistant_phone
            WHERE organization_id=? AND actor_id=? AND source_id=?
            ORDER BY expires_at DESC, id DESC LIMIT 1 FOR SHARE',
            [$row['organization_id'], $actor, $row['phone_id']])->fetch(PDO::FETCH_ASSOC) ?: throw Fault::denied();
        $peer = $this->peer($row['organization_id'], $row['phone_id'], $row['peer_id']);
        return $row + ['phone_context'=>$phone['id'], 'budget_id'=>$phone['budget_id'],
            'peer_name'=>($peer['actor_id'] ?? null) === $actor ? $peer['name'] : null];
    }

    // Reserve an isolated principal at consent. Do not expose it on the phone
    // until the registered client has successfully redeemed the one-use code.
    public function reserve(array $offer, string $consent, string $context, string $actor,
        bool $peer, bool $events): void
    {
        if ($peer && $offer['peer_name'] === null) throw Fault::denied();
        $rights = (new CurrentAccess($this->db))->chatRights($offer['phone_context'], $peer);
        $contact = $this->db->insert(<<<'SQL'
            INSERT INTO contact_point (id, organization_id, actor_id, instance_id, name, capabilities)
            VALUES (:id,:org,:actor,:instance,'ChatGPT','["text.receive.v1","text.reply.v1"]')
            SQL, ['org'=>$offer['organization_id'], 'actor'=>$actor, 'instance'=>(string) Uuid::v7()]);
        $this->db->run('UPDATE access_context SET source_id=? WHERE id=?', [$contact, $context]);
        $this->db->run('INSERT INTO assistant_channel (consent_id,client_id,contact_id,peer_allowed,events_allowed)
            VALUES (?,?,?,?,?)', [$consent, $offer['client_id'], $contact, $peer ? 'true' : 'false', $events ? 'true' : 'false']);
        $this->db->run('INSERT INTO allowed_contact VALUES (?,?,?)', [$offer['organization_id'], $context, $offer['phone_id']]);
        foreach ($rights as $op) {
            $this->db->run('INSERT INTO allowed_operation VALUES (?,?,?)', [$context, $op->operation(), $op->major()]);
        }
    }

    // Called only inside the first successful code exchange, never during rotation.
    public function activate(string $consent, string $codeDeadline): void
    {
        $row = $this->db->run('SELECT ch.*, a.owner_id AS phone_context, r.organization_id, r.owner_id, r.phone_id, r.peer_id
            FROM assistant_channel ch JOIN assistant_registration r USING (client_id)
            JOIN assistant_consent a ON a.id=ch.consent_id WHERE ch.consent_id=? FOR UPDATE OF ch FOR SHARE OF r',
            [$consent])->fetch(PDO::FETCH_ASSOC);
        if (!$row) return;
        $this->db->run('INSERT INTO allowed_contact VALUES (?,?,?)',
            [$row['organization_id'], $row['phone_context'], $row['contact_id']]);
        $this->share('a.id=? AND a.account_login_id IS NOT NULL', $consent);
        if (!$row['peer_allowed']) return;
        // A code that expired waiting for the registration lock must never bind a new peer.
        if (!$this->db->run('SELECT ?::timestamptz > clock_timestamp()', [$codeDeadline])->fetchColumn()
            || $this->offer($row['client_id'], $row['owner_id'])['peer_name'] === null) throw Fault::denied();
        $dialogue = $this->db->insert('INSERT INTO agent_dialogue
            (id,organization_id,owner_id,phone_id,first_id,second_id,assistant_id)
            VALUES (:id,:org,:owner,:phone,:contact,:peer,:assistant)',
            ['org'=>$row['organization_id'], 'owner'=>$row['owner_id'], 'phone'=>$row['phone_id'],
                'contact'=>$row['contact_id'], 'peer'=>$row['peer_id'], 'assistant'=>$consent]);
        $this->db->run('UPDATE assistant_channel SET dialogue_id=? WHERE consent_id=?', [$dialogue,$consent]);
    }

    // A new view still needs the exact registered phone, account and hub.
    // Older consents remain limited to the browser that issued them.
    public function restore(string $context): void
    {
        $this->share('c.id=?', $context);
    }

    private function share(string $filter, string $id): void
    {
        $this->db->run(<<<SQL
            INSERT INTO allowed_contact
            SELECT c.organization_id, c.id, ch.contact_id FROM assistant_phone c
            JOIN assistant_registration r ON r.organization_id=c.organization_id
                AND r.phone_id=c.source_id AND r.owner_id=c.actor_id
            JOIN assistant_channel ch ON ch.client_id=r.client_id
            JOIN assistant_consent a ON a.id=ch.consent_id
            JOIN assistant_phone origin ON origin.id=a.owner_id AND origin.client_id=c.client_id
                AND origin.source_id=c.source_id AND origin.actor_id=c.actor_id AND origin.organization_id=c.organization_id
                AND (a.account_login_id IS NOT NULL OR (origin.expires_at>clock_timestamp() AND origin.device_hash=c.device_hash))
            JOIN app_grant g ON g.consent_id=a.id AND g.revoked_at IS NULL AND g.client_id=r.client_id
                AND g.organization_id=r.organization_id AND g.login_id=coalesce(a.account_login_id,origin.phone_login)
            JOIN allowed_contact prior ON prior.context_id=origin.id AND prior.contact_id=ch.contact_id
            JOIN access_context cloud ON cloud.id=a.context_id AND cloud.revoked_at IS NULL
                AND cloud.expires_at>clock_timestamp() AND cloud.source_id=ch.contact_id
                AND cloud.delegation_id=a.id AND cloud.client_id=r.client_id AND cloud.represented_id=c.actor_id
            JOIN contact_point point ON point.id=ch.contact_id AND point.ended_at IS NULL
            JOIN relying_party client ON client.id=ch.client_id AND client.enabled
            WHERE c.expires_at>clock_timestamp() AND c.login_deadline>clock_timestamp() AND $filter
            ON CONFLICT DO NOTHING
            SQL, [$id]);
    }

    private function peer(string $organization, string $phone, string $peer): ?array
    {
        return $this->db->run('WITH owned AS ('.SessionWindow::OWNED.') '.<<<'SQL'
            SELECT o.actor_id, p.name FROM owned o
            JOIN contact_point p ON p.id=o.contact AND p.capabilities @> '["send.device.v1"]'::jsonb
            JOIN contact_point source ON source.id=o.source_id AND source.actor_id=o.actor_id AND source.ended_at IS NULL
            JOIN device d ON d.id=source.device_id AND d.revoked_at IS NULL
            WHERE o.organization_id=? AND o.source_id=? AND o.contact=? AND o.closed IS NULL
                AND NOT EXISTS (SELECT FROM unavailable_session WHERE contact_id=o.contact)
            FOR SHARE OF p, source, d
            SQL, [$organization, $phone, $peer])->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}
