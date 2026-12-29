<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use PDOException;
use Sowapps\SoHub\Application\Context;
use Sowapps\SoHub\Protocol\Fault;
use Sowapps\SoHub\Protocol\Operation;
use stdClass;

final readonly class SessionAccess
{
    public function __construct(private Database $db) {}

    public function register(Context $host, stdClass $data, bool $imagesEnabled): array
    {
        $scope = $this->db->run(<<<'SQL'
            SELECT p.device_id, owner.id, owner.source_id, owner.actor_id
            FROM managed_credential k JOIN access_context h ON h.id = k.context_id
            JOIN contact_point p ON p.id = h.source_id
            JOIN access_context owner ON owner.id = k.issuer_id
            JOIN allowed_device g ON g.context_id = owner.id AND g.device_id = p.device_id
            WHERE k.kind = 'host' AND k.context_id = ? AND h.expires_at >= ?::timestamptz
                AND owner.source_id IS NOT NULL FOR SHARE
            SQL, [$host->id, $data->valid_until])->fetch(PDO::FETCH_ASSOC);
        if (!$scope || !in_array(Operation::Enroll, (new CurrentAccess($this->db))->current($scope['id'])->operations, true)) {
            throw Fault::denied();
        }
        $credentials = new Credentials($this->db);
        $org = $host->organization;
        try {
            [$actor, $contact] = $credentials->point($org, $scope['device_id'], $data->name, $data->instance);
        } catch (PDOException $error) {
            if ($error->getCode() === '23505') {
                throw new Fault('instance_conflict', 409, 'Choose a new instance identifier.');
            }
            throw $error;
        }
        $result = $credentials->issue($host, 'session', 'mcp', $data->name, $data->valid_until, $actor, $contact,
            [Operation::Send]);
        $this->db->run('INSERT INTO host_binding (organization_id, context_id, target_id, instance_id) VALUES (?, ?, ?, ?)',
            [$org, $host->id, $contact, $data->instance]);
        $this->db->run('INSERT INTO allowed_contact VALUES (?, ?, ?), (?, ?, ?)',
            [$org, $scope['id'], $contact, $org, $result['id'], $scope['source_id']]);
        $choice = $this->db->run('DELETE FROM sharing_choice WHERE context_id = ?
            RETURNING mode, detail, catch_up, predecessor', [$host->id])->fetch(PDO::FETCH_ASSOC);
        if (isset($choice['predecessor'])) {
            $choice = $this->previousChoice($scope, $data, $org, $choice['predecessor']);
        }
        if (isset($data->thread_key)) {
            $this->db->run('INSERT INTO session_thread (contact_id, thread_key) VALUES (?, ?)', [$contact, $data->thread_key]);
            // A person who approves this host from their phone wants the conversation back in Messages.
            // A technical restart reuses the same approval, so a filing made since then stays.
            $this->db->run(<<<'SQL'
                DELETE FROM session_filed f
                USING managed_credential k
                JOIN access_context owner ON owner.id = k.issuer_id AND owner.channel IN ('web', 'phone')
                JOIN management_receipt r ON r.context_id = owner.id AND r.result->>'id' = k.context_id::text
                WHERE k.context_id = ? AND k.kind = 'host' AND r.operation = ? AND f.actor_id = owner.actor_id
                    AND f.organization_id = ? AND f.thread = ? AND f.filed_at <= k.created_at
                SQL, [$host->id, Operation::Enroll->value, $org, $data->thread_key]);
        }
        // Advisory capabilities grant neither access nor permission to send or replay.
        foreach (['queue_status'=>'queue.report.v1','withheld_status'=>'withheld.report.v1'] as $field=>$capability) {
            if ($data->$field ?? false) {
                $this->db->run('UPDATE contact_point SET capabilities = capabilities || ?::jsonb WHERE id = ?',
                    [json_encode([$capability], JSON_THROW_ON_ERROR), $contact]);
            }
        }
        if ($data->steering ?? false) {
            $this->db->run("UPDATE contact_point SET capabilities = capabilities || '[\"turn.steer.v1\"]'::jsonb
                WHERE id = ?", [$contact]);
        }
        if (($data->images ?? false) && $imagesEnabled) {
            $this->db->run("UPDATE contact_point SET capabilities = capabilities || '[\"image.receive.v1\"]'::jsonb
                WHERE id = ?", [$contact]);
        }
        if ($data->sharing ?? false) {
            foreach ([Operation::Observe, Operation::Publish] as $permission) {
                if (!in_array($permission, $host->operations, true)) {
                    throw Fault::denied();
                }
            }
            $this->db->run('INSERT INTO session_sharing (contact_id, mode, detail, catch_up, checked_at, incomplete)
                VALUES (?, ?, ?, ?, ?, ?)', [$contact, $choice['mode'] ?? 'explicit',
                $choice['detail'] ?? 'dialogue', $choice['catch_up'] ?? 5, $choice['checked_at'] ?? null,
                !empty($choice['incomplete']) ? 'true' : 'false']);
            $this->db->run("UPDATE contact_point SET capabilities = capabilities || '[\"sync.session.v1\"]'::jsonb
                WHERE id = ?", [$contact]);
        }
        if ($data->outbound ?? false) {
            if (!($data->sharing ?? false)) {
                throw Fault::invalid();
            }
            $this->db->run("UPDATE contact_point SET capabilities = capabilities || '[\"send.device.v1\"]'::jsonb
                WHERE id = ?", [$contact]);
            $result['recipient_id'] = $scope['source_id'];
        }
        return $result + ['contact_point_id' => $contact];
    }

    /** A thread hint alone never grants transcript access. A withdrawn or
     * unshared predecessor must not let us fall back to an older choice. */
    private function previousChoice(array $owner, stdClass $data, string $org, string $prior): array|false
    {
        if (!isset($data->thread_key) || !($data->sharing ?? false)) return false;
        // Serialize competing registrations before checking for a successor.
        $this->db->run('SELECT contact_id FROM session_sharing WHERE contact_id=? FOR UPDATE', [$prior]);
        return $this->db->run('WITH owned AS ('.SessionWindow::OWNED.') '.<<<'SQL'
            SELECT s.mode, s.detail, s.catch_up,
                CASE WHEN s.mode='demand' THEN s.checked_at END AS checked_at,
                s.mode='demand' AND s.incomplete AS incomplete
            FROM owned o
            JOIN allowed_contact g ON g.contact_id=o.contact AND g.context_id=?
            JOIN session_thread t ON t.contact_id=o.contact
            JOIN session_sharing s ON s.contact_id=o.contact
            WHERE o.contact=? AND o.actor_id=? AND o.organization_id=? AND o.source_id=?
                AND o.device_id=? AND o.closed IS NOT NULL AND o.name=? AND t.thread_key=?
                AND NOT EXISTS (
                    SELECT 1 FROM session_thread n JOIN contact_point p ON p.id=n.contact_id
                    WHERE n.thread_key=t.thread_key AND p.organization_id=o.organization_id
                        AND n.contact_id > o.contact)
            FOR SHARE OF g, s
            SQL, [$owner['id'], $prior, $owner['actor_id'], $org, $owner['source_id'],
                $owner['device_id'], $data->name, $data->thread_key])->fetch(PDO::FETCH_ASSOC);
    }

    public function end(Context $host, stdClass $data): array
    {
        $id = $this->db->run(<<<'SQL'
            UPDATE contact_point p SET ended_at = clock_timestamp()
            FROM host_binding b, managed_credential k
            WHERE b.target_id = p.id AND b.context_id = ? AND k.context_id = b.context_id AND k.kind = 'host'
                AND b.revoked_at IS NULL AND p.ended_at IS NULL AND p.id = ?
                AND b.instance_id = p.instance_id AND p.instance_id = ? RETURNING p.id
            SQL, [$host->id, $data->contact_point_id, $data->instance])->fetchColumn();
        return ['id' => $id ?: throw Fault::hidden()];
    }
}
