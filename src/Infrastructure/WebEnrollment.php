<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use Sowapps\SoHub\Application\Context;
use Sowapps\SoHub\Application\DeviceEnrollment;
use Sowapps\SoHub\Protocol\Fault;
use Sowapps\SoHub\Protocol\Operation;
use stdClass;
use Symfony\Component\Uid\Uuid;

final readonly class WebEnrollment implements DeviceEnrollment
{
    public function __construct(private Database $db) {}

    public function challenge(): DeviceChallenge
    {
        return new DeviceChallenge($this->db, new CurrentAccess($this->db), $this, 300, 3);
    }

    public function change(Context $caller, Operation $operation, stdClass $data): array
    {
        $challenge = $this->challenge();
        if ($operation === Operation::PairStart) {
            return $challenge->issue($caller->id);
        }
        $id = $data->challenge_id;
        if ($operation === Operation::PairOffer) {
            $matches = $this->db->run('SELECT 1 FROM device_challenge WHERE id = ? AND organization_id = ?
                AND actor_id = ? AND context_id <> ? FOR UPDATE',
                [$id, $caller->organization, $caller->actor, $caller->id])->fetchColumn();
            return ['id' => $id, 'accepted' => $matches
                && $challenge->prove($id, $data->code, $caller->id, $data->name)];
        }
        $challenge->consume($caller->id, $id, $data->candidate_id);
        return ['id' => $id];
    }

    public function authorize(Context $requester): void
    {
        if (!$requester->source || !in_array(Operation::PairConfirm, $requester->operations, true)) {
            throw Fault::denied();
        }
    }

    public function attach(Context $requester, string $candidate, string $name): void
    {
        // The candidate is the authenticated context, never a browser-supplied device UUID.
        $this->db->run('SELECT id FROM access_context WHERE id = ? FOR UPDATE', [$candidate]);
        $phone = (new CurrentAccess($this->db))->current($candidate);
        if ($phone->actor !== $requester->actor || $phone->organization !== $requester->organization
            || $phone->source !== null || !in_array(Operation::PairOffer, $phone->operations, true)) {
            throw Fault::denied();
        }
        $args = ['org' => $phone->organization, 'person' => $phone->actor, 'name' => $name];
        $device = $this->db->insert('INSERT INTO device (id, organization_id, owner_id, name)
            VALUES (:id, :org, :person, :name)', $args);
        $point = $this->db->insert(<<<'SQL'
            INSERT INTO contact_point (id, organization_id, actor_id, device_id, name, instance_id, capabilities)
            VALUES (:id, :org, :person, :device, :name, :instance, '["text.receive.v1","text.reply.v1"]')
            SQL, $args + ['device' => $device, 'instance' => (string) Uuid::v7()]);
        $this->db->run("UPDATE access_context SET source_id = ?, channel = 'phone' WHERE id = ?", [$point, $candidate]);
        foreach ([$requester->id, $candidate] as $context) {
            $this->db->run('INSERT INTO allowed_device VALUES (?, ?, ?)', [$phone->organization, $context, $device]);
        }
        if ($this->db->run('SELECT 1 FROM web_login WHERE context_id = ?', [$candidate])->fetchColumn()) {
            foreach ([Operation::Devices, Operation::Contacts, Operation::Send, Operation::History, Operation::Message,
                Operation::Inbox, Operation::Receive, Operation::Preferences, Operation::Configure, Operation::RemoveDevice, Operation::Enroll] as $op) {
                $this->db->run('INSERT INTO allowed_operation VALUES (?,?,?) ON CONFLICT DO NOTHING',
                    [$candidate, $op->operation(), $op->major()]);
            }
        }
        // Only sessions already granted to the phone may answer its own messages.
        $this->db->run(<<<'SQL'
            INSERT INTO allowed_contact
            SELECT c.organization_id, c.id, ? FROM allowed_contact g
            JOIN access_context c ON c.source_id = g.contact_id AND c.organization_id = g.organization_id
            JOIN managed_credential k ON k.context_id = c.id AND k.kind = 'session'
            WHERE g.context_id = ? AND c.revoked_at IS NULL AND c.expires_at > clock_timestamp()
            ON CONFLICT DO NOTHING
            SQL, [$point, $candidate]);
    }
}
