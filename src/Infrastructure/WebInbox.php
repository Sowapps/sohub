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
            WHERE m.organization_id = ? AND m.target_id = ? AND m.source_id = coalesce(?::uuid, m.source_id)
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

    public function receive(Context $caller, string $delivery, int $revision): array
    {
        $item = $this->pending($caller, delivery: $delivery)['items'][0] ?? null;
        if (!$item || $item['revision'] !== $revision) {
            throw Fault::hidden();
        }
        $this->db->run('DELETE FROM delivery_work WHERE delivery_id = ?', [$delivery]);
        $this->db->run("UPDATE delivery SET state = 'received', revision = revision + 1,
            changed_at = clock_timestamp() WHERE id = ?", [$delivery]);
        return ['id' => $delivery];
    }
}
