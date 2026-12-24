<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use Sowapps\SoHub\Application\Context;
use Sowapps\SoHub\Protocol\Fault;
use Sowapps\SoHub\Protocol\Operation;

final readonly class WebInbox
{
    public function __construct(private Database $db) {}

    // Reading the envelope alone does not establish receipt. The authenticated
    // browser acknowledges the exact version it decoded in a second request.
    public function pending(Context $caller, ?string $peer = null, ?string $delivery = null, bool $alertsOnly = false): array
    {
        if (!$caller->source || !in_array(Operation::History, $caller->operations, true)
            || !in_array(Operation::Inbox, $caller->operations, true)) {
            throw Fault::denied();
        }
        $access = new CurrentAccess($this->db);
        $rows = $this->db->run(<<<'SQL'
            SELECT m.*, a.context_id, a.delegation_id, a.session_id, d.id AS delivery_id, d.revision
            FROM delivery d JOIN message m ON m.id = d.message_id
            JOIN message_audit a ON a.message_id = m.id
            JOIN contact_point p ON p.id = m.target_id AND p.instance_id = m.target_instance_id
            LEFT JOIN delivery_work w ON w.delivery_id = d.id
            JOIN allowed_contact g ON g.context_id = ? AND g.contact_id = m.source_id
            -- Do not let an expired session occupy the first page of the shared inbox.
            -- The full authorization is checked again under lock below.
            JOIN access_context origin ON origin.id=a.context_id AND origin.revoked_at IS NULL
                AND origin.expires_at>statement_timestamp() AND origin.source_id=m.source_id
            JOIN allowed_contact destination ON destination.context_id=origin.id AND destination.contact_id=m.target_id
            JOIN allowed_operation op ON op.context_id=origin.id AND op.operation=m.operation AND op.major=m.major
            JOIN contact_point peer ON peer.id=m.source_id AND peer.ended_at IS NULL
            JOIN membership author ON author.organization_id=peer.organization_id AND author.actor_id=peer.actor_id AND author.enabled
            LEFT JOIN device host ON host.id=peer.device_id
            WHERE m.organization_id = ? AND m.target_id = ? AND m.source_id = coalesce(?::uuid, m.source_id)
                AND host.revoked_at IS NULL
                AND NOT EXISTS (SELECT FROM unavailable_session WHERE contact_id=m.source_id)
                AND NOT EXISTS (SELECT FROM person_access WHERE actor_id IN (origin.actor_id, origin.represented_id) AND NOT usable)
                AND d.id = coalesce(?::uuid, d.id) AND (NOT m.silent OR ?::boolean)
                AND (
                    (w.delivery_id IS NOT NULL AND d.state = 'recorded' AND m.expires_at > statement_timestamp())
                    OR (?::boolean AND d.state IN ('recorded', 'expired') AND m.expires_at <= statement_timestamp()
                        AND m.channel = 'session' AND m.content->>'type' = 'text'
                        AND EXISTS (SELECT 1 FROM managed_credential k
                            WHERE k.context_id = a.context_id AND k.kind = 'session' AND k.audience = 'mcp'))
                )
                AND NOT EXISTS (SELECT 1 FROM host_binding b WHERE b.target_id = p.id AND b.revoked_at IS NULL)
                AND NOT EXISTS (SELECT 1 FROM delivery_attempt t WHERE t.delivery_id = d.id)
            ORDER BY d.id LIMIT 20 FOR UPDATE OF d
            SQL, [$caller->id, $caller->organization, $caller->source, $peer, $delivery,
                $alertsOnly ? 'false' : 'true', $alertsOnly ? 'false' : 'true'])->fetchAll(PDO::FETCH_ASSOC);
        $items = [];
        foreach ($rows as $row) {
            try {
                $access->target($caller, $row['source_id']);
                CurrentAccess::checkSender($access, $row);
            } catch (Fault $error) {
                if (!in_array($error->status, [403, 404, 409], true)) {
                    throw $error;
                }
                continue;
            }
            $items[] = ['id' => $row['delivery_id'], 'revision' => $row['revision'],
                'contact_point_id' => $row['source_id'], 'message_id' => $row['id'],
                'text' => json_decode($row['content'], flags: JSON_THROW_ON_ERROR)->text];
        }
        return ['items' => $items];
    }

    public function hasUnopened(Context $caller): bool
    {
        return (bool) $this->db->run(<<<'SQL'
            SELECT 1 FROM delivery d JOIN message m ON m.id=d.message_id
            JOIN contact_point v ON v.id=m.target_id AND v.instance_id=m.target_instance_id
            JOIN allowed_contact g ON g.context_id=? AND g.contact_id=m.source_id
            JOIN contact_point p ON p.id=m.source_id AND p.ended_at IS NULL
            JOIN membership a ON a.organization_id=p.organization_id AND a.actor_id=p.actor_id AND a.enabled
            LEFT JOIN device h ON h.id=p.device_id
            WHERE d.organization_id=? AND m.target_id=? AND d.unopened AND h.revoked_at IS NULL
                AND NOT EXISTS (SELECT FROM unavailable_session WHERE contact_id=p.id)
                AND NOT EXISTS (SELECT FROM person_access WHERE actor_id=p.actor_id AND NOT usable)
            LIMIT 1
            SQL, [$caller->id, $caller->organization, $caller->source])->fetchColumn();
    }

    // Only the original recipient can clear the indicator for a rendered entry.
    // Preserve the receipt timestamp, even when opening it hours later.
    private function opened(Context $caller, string $delivery, int $revision): array
    {
        if (!$caller->source || !in_array(Operation::History, $caller->operations, true)
            || !in_array(Operation::Inbox, $caller->operations, true)) throw Fault::denied();
        $row = $this->db->run(<<<'SQL'
            SELECT m.source_id FROM delivery d JOIN message m ON m.id=d.message_id
            JOIN contact_point v ON v.id=m.target_id AND v.instance_id=m.target_instance_id
            WHERE d.id=? AND d.organization_id=? AND m.target_id=? AND d.revision=? AND d.unopened
            FOR UPDATE OF d
            SQL, [$delivery, $caller->organization, $caller->source, $revision])->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw Fault::hidden();
        (new CurrentAccess($this->db))->target($caller, $row['source_id']);
        $this->db->run('UPDATE delivery SET unopened=false, revision=revision+1 WHERE id=?', [$delivery]);
        return ['id'=>$delivery];
    }

    public function receive(Context $caller, string $delivery, int $revision, ?string $presentation = null): array
    {
        if ($presentation === 'opened') return $this->opened($caller, $delivery, $revision);
        $item = $this->pending($caller, delivery: $delivery)['items'][0] ?? null;
        if (!$item || $item['revision'] !== $revision) {
            throw Fault::hidden();
        }
        $this->db->run('DELETE FROM delivery_work WHERE delivery_id = ?', [$delivery]);
        $this->db->run("UPDATE delivery SET state = 'received', revision = delivery.revision + 1,
            changed_at = clock_timestamp(), unopened = (?::boolean AND NOT m.silent)
            FROM message m WHERE delivery.id = ? AND m.id=delivery.message_id",
            [$presentation === 'deferred' ? 'true' : 'false', $delivery]);
        return ['id' => $delivery];
    }
}
