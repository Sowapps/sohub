<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use Sowapps\SoHub\Application\Context;
use Sowapps\SoHub\Protocol\Fault;
use Symfony\Component\Uid\Uuid;

final readonly class Credentials
{
    public function __construct(private Database $db) {}

    public function issue(Context $owner, string $kind, string $audience, string $name, string $until,
        string $actor, ?string $source, array $operations, ?string $represented = null): array
    {
        if (trim($name) === '' || preg_match('/[[:cntrl:]]/u', $name) || strtotime($until) <= time()) {
            throw Fault::invalid();
        }
        $secret = 'sh_'.bin2hex(random_bytes(32));
        $context = $this->db->insert(<<<'SQL'
            INSERT INTO access_context (id, organization_id, actor_id, represented_id, client_id, session_id,
                source_id, channel, expires_at, budget_id)
            SELECT :id, organization_id, :actor, :represented, :client, :session, :source, :channel, :expires, budget_id
            FROM access_context WHERE id = :owner
            SQL, ['actor' => $actor, 'represented' => $represented, 'client' => (string) Uuid::v7(),
                'session' => (string) Uuid::v7(), 'source' => $source, 'channel' => $kind,
                'expires' => $until, 'owner' => $owner->id]);
        $this->db->run('INSERT INTO managed_credential
            (context_id, organization_id, issuer_id, kind, audience, label, fingerprint) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$context, $owner->organization, $owner->id, $kind, $audience, $name, hash('sha256', $secret)]);
        foreach ($operations as $operation) {
            $this->db->run('INSERT INTO allowed_operation VALUES (?, ?, ?)',
                [$context, $operation->operation(), $operation->major()]);
        }
        return ['id' => $context, 'valid_until' => $until, 'credential' => $secret];
    }

    public function point(string $organization, string $device, string $name, ?string $instance = null): array
    {
        $actor = (string) Uuid::v7();
        $this->db->run('INSERT INTO membership (organization_id, actor_id) VALUES (?, ?)', [$organization, $actor]);
        $point = $this->db->insert(<<<'SQL'
            INSERT INTO contact_point (id, organization_id, device_id, actor_id, instance_id, name, capabilities)
            VALUES (:id, :org, :device, :actor, :instance, :name, :capabilities)
            SQL, ['org' => $organization, 'device' => $device, 'actor' => $actor, 'instance' => $instance,
                'name' => $name, 'capabilities' => $instance ? '["text.receive.v1","text.reply.v1"]' : '[]']);
        return [$actor, $point];
    }
}
