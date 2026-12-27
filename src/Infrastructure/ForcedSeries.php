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
            SELECT m.id, d.state FROM delivery d JOIN message m ON m.id = d.message_id LEFT JOIN message last ON last.id = ?
            WHERE m.organization_id = ? AND m.source_id = ? AND m.actor_id = ? AND m.target_id = ? AND m.channel IN ('web', 'phone')
                AND (last.id IS NULL OR (m.created_at, m.id) <= (last.created_at, last.id))
                AND (d.state='recorded' OR (d.state='transmitted' AND d.queued_at IS NOT NULL
                    AND d.started_at IS NULL AND d.withheld_at IS NULL AND m.observed_as IS NULL
                    AND EXISTS (SELECT FROM host_binding b WHERE b.target_id=m.target_id
                        AND b.instance_id=m.target_instance_id AND b.revoked_at IS NULL)))
                -- A later guidance message does not change an explicit native
                -- choice. A direct force action on the series still can.
                AND (last.id IS NOT NULL OR m.content->>'timing' IS DISTINCT FROM 'native')
                AND m.withdrawn_at IS NULL AND m.expires_at > clock_timestamp()
            ORDER BY m.created_at, m.id FOR UPDATE OF d, m
            SQL, [$message, $caller->organization, $caller->source, $caller->actor, $target])->fetchAll(PDO::FETCH_ASSOC);
        // A queued receipt only permits a steering signal for the native input.
        // No change to its attempt, no re-dispatch of a transmitted message.
        return array_column(array_filter($series, fn (array $row): bool => $row['state']==='transmitted' || (bool) $this->db->run(<<<'SQL'
            SELECT 1 FROM delivery d WHERE d.message_id = ? AND d.state = 'recorded'
                AND NOT EXISTS (SELECT 1 FROM delivery_attempt a WHERE a.delivery_id = d.id AND a.outcome IS DISTINCT FROM 'deferred')
            SQL, [$row['id']])->fetchColumn()),'id');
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
