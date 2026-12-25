<?php

declare(strict_types=1);

/** @author Florent HAZARD <f.hazard@sowapps.com> */

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use Sowapps\SoHub\Application\Context;

/** The messages of a person that still wait for one session, handed over in their order during its work. */
final readonly class ForcedSeries
{
    public function __construct(private Database $db) {}

    /**
     * Waiting messages up to this one, or all of them, never those the session may already have.
     *
     * @return list<string>
     */
    public function through(Context $caller, string $target, ?string $message = null): array
    {
        // Same lock as a host dispatch, oldest first. Read again under the lock: a dispatch may just have won.
        $series = $this->db->run(<<<'SQL'
            SELECT m.id FROM delivery d JOIN message m ON m.id = d.message_id LEFT JOIN message last ON last.id = ?
            WHERE m.organization_id = ? AND m.source_id = ? AND m.actor_id = ? AND m.target_id = ? AND m.channel IN ('web', 'phone')
                AND (last.id IS NULL OR (m.created_at, m.id) <= (last.created_at, last.id))
                AND d.state = 'recorded' AND m.withdrawn_at IS NULL AND m.expires_at > clock_timestamp()
            ORDER BY m.created_at, m.id FOR UPDATE OF d, m
            SQL, [$message, $caller->organization, $caller->source, $caller->actor, $target])->fetchAll(PDO::FETCH_COLUMN);
        return array_values(array_filter($series, fn (string $id): bool => (bool) $this->db->run(<<<'SQL'
            SELECT 1 FROM delivery d WHERE d.message_id = ? AND d.state = 'recorded'
                AND NOT EXISTS (SELECT 1 FROM delivery_attempt a WHERE a.delivery_id = d.id AND a.outcome IS DISTINCT FROM 'deferred')
            SQL, [$id])->fetchColumn()));
    }

    /** @param list<string> $messages */
    public function force(array $messages): void
    {
        foreach ($messages as $id) {
            // The new revision refuses a dispatch prepared before this decision. The host asks again.
            $this->db->run('UPDATE delivery SET revision = revision + 1, changed_at = clock_timestamp() WHERE message_id = ?
                AND EXISTS (SELECT 1 FROM message WHERE id = message_id AND forced_at IS NULL)', [$id]);
            $this->db->run('UPDATE message SET forced_at = coalesce(forced_at, clock_timestamp()) WHERE id = ?', [$id]);
        }
    }
}
