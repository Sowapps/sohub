<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure\Queue;

use Sowapps\SoHub\Infrastructure\Database;

// Bound every pass. Live delivery transactions take precedence over repairs.
final readonly class Maintenance
{
    public function __construct(private Database $db) {}

    public function __invoke(Reconcile $message): void
    {
        $this->db->transaction(function () {
            // An unconfirmed attempt is already unknown in delivery_status.
            // Advancing its revision here would invalidate in-flight proof.
            // pending_work excludes it even without materializing the timeout.
            $this->db->run(<<<'SQL'
                WITH expired AS (
                    SELECT d.id, v.state FROM delivery d JOIN delivery_status v ON v.id = d.id
                    WHERE d.state = 'recorded' AND v.state = 'expired'
                    ORDER BY d.id LIMIT 100 FOR UPDATE OF d SKIP LOCKED
                )
                UPDATE delivery d SET state = e.state, revision = revision + 1, changed_at = clock_timestamp()
                FROM expired e WHERE d.id = e.id
                SQL);
            $this->db->run(<<<'SQL'
                DELETE FROM delivery_work WHERE delivery_id IN (
                    SELECT q.delivery_id FROM delivery_work q JOIN delivery d ON d.id = q.delivery_id
                    WHERE NOT EXISTS (SELECT 1 FROM pending_work p WHERE p.id = d.id)
                    ORDER BY d.id LIMIT 100 FOR UPDATE OF d SKIP LOCKED
                )
                SQL);
            $this->db->run(<<<'SQL'
                INSERT INTO delivery_work (delivery_id)
                SELECT d.id FROM delivery d JOIN pending_work p ON p.id = d.id
                WHERE NOT EXISTS (SELECT 1 FROM delivery_work q WHERE q.delivery_id = d.id)
                ORDER BY d.id LIMIT 100 FOR UPDATE OF d SKIP LOCKED
                ON CONFLICT DO NOTHING
                SQL);
            foreach (['list_cursor', 'mcp_session', 'device_challenge', 'message_reaction_request'] as $table) {
                $this->db->run("DELETE FROM $table WHERE id IN (SELECT id FROM $table"
                    .' WHERE expires_at <= statement_timestamp() ORDER BY expires_at LIMIT 100 FOR UPDATE SKIP LOCKED)');
            }
        });
    }
}
