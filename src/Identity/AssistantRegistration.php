<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Identity;

use PDO;
use Sowapps\SoHub\Application\{AssistantRights, Context};
use Sowapps\SoHub\Infrastructure\{Database, SessionWindow};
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
            $owner = $this->peer($organization, $phone, $peer)['actor_id'];
            $client = $this->db->insert("INSERT INTO relying_party (id,name,redirect_uri,kind)
                VALUES (:id,'ChatGPT',:callback,'assistant')", ['callback' => $callback]);
            $this->db->run('INSERT INTO assistant_registration VALUES (?,?,?,?,?)',
                [$client, $organization, $owner, $phone, $peer]);
            return $client;
        });
    }

    /** A reserved client must never fall back to ordinary directory consent. */
    public function offer(string $client, string $actor): ?array
    {
        $row = $this->db->run('SELECT * FROM assistant_registration WHERE client_id=? FOR SHARE', [$client])
            ->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;
        if ($row['owner_id'] !== $actor) throw Fault::denied();
        $peer = $this->peer($row['organization_id'], $row['phone_id'], $row['peer_id']);
        if ($peer['actor_id'] !== $actor) throw Fault::denied();
        return $row + ['peer_name' => $peer['name']];
    }

    // Reserve an isolated principal at consent. Do not expose it on the phone
    // until the registered client has successfully redeemed the one-use code.
    public function reserve(array $offer, Context $person, string $consent, string $context, string $actor,
        bool $peer, bool $events): void
    {
        if (!$person->canChooseTiming() || $person->source !== $offer['phone_id']) throw Fault::denied();
        $contact = $this->db->insert(<<<'SQL'
            INSERT INTO contact_point (id, organization_id, actor_id, instance_id, name, capabilities)
            VALUES (:id,:org,:actor,:instance,'ChatGPT','["text.receive.v1","text.reply.v1"]')
            SQL, ['org'=>$person->organization, 'actor'=>$actor, 'instance'=>(string) Uuid::v7()]);
        $this->db->run('UPDATE access_context SET source_id=? WHERE id=?', [$contact, $context]);
        $this->db->run('INSERT INTO assistant_channel (consent_id,client_id,contact_id,peer_allowed,events_allowed)
            VALUES (?,?,?,?,?)', [$consent, $offer['client_id'], $contact, $peer ? 'true' : 'false', $events ? 'true' : 'false']);
        $this->db->run('INSERT INTO allowed_contact VALUES (?,?,?)', [$person->organization, $context, $person->source]);
        foreach (AssistantRights::select($person, $peer) as $op) {
            $this->db->run('INSERT INTO allowed_operation VALUES (?,?,?)', [$context, $op->operation(), $op->major()]);
        }
    }

    // Called only inside the first successful code exchange, never during rotation.
    public function activate(string $consent): void
    {
        $row = $this->db->run('SELECT ch.*, a.owner_id AS phone_context, r.organization_id, r.owner_id, r.phone_id, r.peer_id
            FROM assistant_channel ch JOIN assistant_registration r USING (client_id)
            JOIN assistant_consent a ON a.id=ch.consent_id WHERE ch.consent_id=? FOR UPDATE OF ch',
            [$consent])->fetch(PDO::FETCH_ASSOC);
        if (!$row) return;
        $this->db->run('INSERT INTO allowed_contact VALUES (?,?,?)',
            [$row['organization_id'], $row['phone_context'], $row['contact_id']]);
        if (!$row['peer_allowed']) return;
        $this->offer($row['client_id'], $row['owner_id']);
        $dialogue = $this->db->insert('INSERT INTO agent_dialogue
            (id,organization_id,owner_id,phone_id,first_id,second_id) VALUES (:id,:org,:owner,:phone,:contact,:peer)',
            ['org'=>$row['organization_id'], 'owner'=>$row['owner_id'], 'phone'=>$row['phone_id'],
                'contact'=>$row['contact_id'], 'peer'=>$row['peer_id']]);
        $this->db->run('UPDATE assistant_channel SET dialogue_id=? WHERE consent_id=?', [$dialogue,$consent]);
    }

    // A cloud contact has no device of its own. Restore only a still-live
    // grant issued from this same browser and phone, never by actor alone.
    public function restore(string $context): void
    {
        $this->db->run(<<<'SQL'
            INSERT INTO allowed_contact
            SELECT c.organization_id, c.id, ch.contact_id FROM access_context c
            JOIN web_login current_login ON current_login.context_id=c.id
            JOIN assistant_registration r ON r.organization_id=c.organization_id
                AND r.phone_id=c.source_id AND r.owner_id=c.actor_id
            JOIN assistant_channel ch ON ch.client_id=r.client_id
            JOIN assistant_consent a ON a.id=ch.consent_id
            JOIN access_context origin ON origin.id=a.owner_id AND origin.revoked_at IS NULL
                AND origin.expires_at>clock_timestamp() AND origin.client_id=c.client_id
            JOIN web_login original_login ON original_login.context_id=origin.id
                AND original_login.device_hash=current_login.device_hash
            JOIN allowed_contact prior ON prior.context_id=origin.id AND prior.contact_id=ch.contact_id
            JOIN access_context cloud ON cloud.id=a.context_id AND cloud.revoked_at IS NULL
                AND cloud.expires_at>clock_timestamp() AND cloud.source_id=ch.contact_id
            JOIN contact_point point ON point.id=ch.contact_id AND point.ended_at IS NULL
            JOIN relying_party client ON client.id=ch.client_id AND client.enabled
            WHERE c.id=? ON CONFLICT DO NOTHING
            SQL, [$context]);
    }

    private function peer(string $organization, string $phone, string $peer): array
    {
        return $this->db->run('WITH owned AS ('.SessionWindow::OWNED.') '.<<<'SQL'
            SELECT o.actor_id, p.name FROM owned o
            JOIN contact_point p ON p.id=o.contact AND p.capabilities @> '["send.device.v1"]'::jsonb
            JOIN contact_point source ON source.id=o.source_id AND source.actor_id=o.actor_id AND source.ended_at IS NULL
            JOIN device d ON d.id=source.device_id AND d.revoked_at IS NULL
            WHERE o.organization_id=? AND o.source_id=? AND o.contact=? AND o.closed IS NULL
                AND NOT EXISTS (SELECT FROM unavailable_session WHERE contact_id=o.contact)
            FOR SHARE OF p, source, d
            SQL, [$organization, $phone, $peer])->fetch(PDO::FETCH_ASSOC) ?: throw Fault::denied();
    }
}
