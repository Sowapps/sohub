<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use Sowapps\SoHub\Application\Context;
use Sowapps\SoHub\Protocol\{Fault, Operation};

/** Shared ownership gate for explicitly requested operations on a live editor. */
final readonly class TerminalControl
{
    public function __construct(private Database $db, private CurrentAccess $access) {}

    public function viewer(Context $viewer, array $row): void
    {
        if (!$viewer->canChooseTiming() || !in_array(Operation::Configure, $viewer->operations, true)
            || !in_array(Operation::History, $viewer->operations, true)) throw Fault::hidden();
        $this->access->target($viewer, $row['contact_id']);
        if (!$this->db->run('WITH owned AS ('.SessionWindow::OWNED.') '.<<<'SQL'
            SELECT 1 FROM owned w JOIN host_binding b ON b.target_id=w.contact AND b.instance_id=w.instance_id
            WHERE w.contact=? AND w.instance_id=? AND w.closed IS NULL AND w.deadline>clock_timestamp()
                AND w.organization_id=? AND w.source_id=? AND w.actor_id=? AND b.context_id=?
                AND b.revoked_at IS NULL FOR SHARE OF b
            SQL, [$row['contact_id'], $row['instance_id'], $viewer->organization, $viewer->source,
                $viewer->actor, $row['host_id']])->fetchColumn()) throw Fault::hidden();
    }
}
