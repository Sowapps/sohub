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
    public function pending(Context $caller, ?string $peer = null, ?string $delivery = null, bool $alertsOnly = false,
        bool $newest = false): array
    {
        if (!$caller->source || !in_array(Operation::History, $caller->operations, true)
            || !in_array(Operation::Inbox, $caller->operations, true)) {
            throw Fault::denied();
        }
        $access = new CurrentAccess($this->db);
        // The page boundary applies after the final sender and target checks.
        // Skip a denied page using the last examined ID, without returning a cursor.
        $after = $newest ? 'ffffffff-ffff-ffff-ffff-ffffffffffff' : '00000000-0000-0000-0000-000000000000';
        $direction = $newest ? 'DESC' : 'ASC';
        $comparison = $newest ? '<' : '>';
        $items = [];
        do {
            // The shared inbox starts at its newest page. Lock a page in the
            // same order as grouped receipts, even when reading backwards.
            $rows = $this->db->run(<<<SQL
                WITH page AS (
                SELECT m.*, a.context_id, a.delegation_id, a.session_id, d.id AS delivery_id, d.revision AS delivery_revision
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
                    AND d.id {$comparison} ?::uuid
                ORDER BY d.id {$direction} LIMIT 20
                )
                SELECT page.* FROM page JOIN delivery lock_row
                    ON lock_row.id=page.delivery_id AND lock_row.revision=page.delivery_revision
                ORDER BY lock_row.id FOR UPDATE OF lock_row
                SQL, [$caller->id, $caller->organization, $caller->source, $peer, $delivery,
                    $alertsOnly ? 'false' : 'true', $alertsOnly ? 'false' : 'true', $after])->fetchAll(PDO::FETCH_ASSOC);
            if ($newest) $rows = array_reverse($rows);
            foreach ($rows as $row) {
                $after = $row['delivery_id'];
                try {
                    $access->target($caller, $row['source_id']);
                    CurrentAccess::checkSender($access, $row);
                } catch (Fault $error) {
                    if (!in_array($error->status, [403, 404, 409], true)) {
                        throw $error;
                    }
                    continue;
                }
                $items[] = ['id' => $row['delivery_id'], 'revision' => $row['delivery_revision'],
                    'contact_point_id' => $row['source_id'], 'message_id' => $row['id'],
                    'text' => json_decode($row['content'], flags: JSON_THROW_ON_ERROR)->text];
                if (count($items) === 20) break 2;
            }
        } while (count($rows) === 20);
        return ['items' => $newest ? array_reverse($items) : $items];
    }

    // Share exactly the same predicate between the indicator and its removal.
    // A previous address may be read only through the original device's retained grant.
    private function unopened(Context $caller, ?string $delivery = null, ?int $revision = null, ?array $through = null): array
    {
        if (!$caller->source || !in_array(Operation::History, $caller->operations, true)
            || !in_array(Operation::Inbox, $caller->operations, true)) throw Fault::denied();
        $params = ['context'=>$caller->id, 'organization'=>$caller->organization, 'source'=>$caller->source];
        $retained = 'false';
        $family = '';
        if (!$caller->represented && !$caller->delegation && in_array($caller->channel, ['web','phone'], true)) {
            $params['actor'] = $caller->actor;
            $family = 'WITH family AS ('.SessionWindow::continuous().') ';
            $retained = 'EXISTS (SELECT FROM family WHERE contact=p.id AND closed IS NOT NULL)';
        }
        $sql = $family.<<<SQL
            SELECT d.id FROM delivery d JOIN message m ON m.id=d.message_id
            JOIN contact_point v ON v.id=m.target_id AND v.instance_id=m.target_instance_id
            JOIN allowed_contact g ON g.context_id=:context AND g.contact_id=m.source_id
            JOIN contact_point p ON p.id=m.source_id
            JOIN membership a ON a.organization_id=p.organization_id AND a.actor_id=p.actor_id AND a.enabled
            LEFT JOIN device h ON h.id=p.device_id
            WHERE d.organization_id=:organization AND m.target_id=:source AND d.unopened AND h.revoked_at IS NULL
                AND ($retained OR (p.ended_at IS NULL AND NOT EXISTS (SELECT FROM unavailable_session WHERE contact_id=p.id)))
                AND NOT EXISTS (SELECT FROM person_access WHERE actor_id=p.actor_id AND NOT usable)
            SQL;
        if ($delivery !== null) {
            $sql .= ' AND d.id=:delivery AND d.revision=:revision FOR UPDATE OF d FOR SHARE OF g';
            $params += ['delivery'=>$delivery,'revision'=>$revision];
        } elseif ($through !== null) {
            // The newest displayed row may be outgoing or on a previous address.
            // Require a visible anchor in the very same authorized conversation.
            $peer = $family === '' ? '=:peer' : 'IN (SELECT :peer::uuid UNION ALL SELECT contact FROM family WHERE head=:peer)';
            $sql .= <<<SQL
                 AND m.source_id $peer AND (m.created_at,m.id) <= (
                    SELECT coalesce(shown.history_at,shown.created_at), shown.id FROM message shown
                    JOIN delivery proof ON proof.message_id=shown.id
                    JOIN allowed_contact a ON a.context_id=:context AND a.contact_id=CASE
                        WHEN shown.source_id=:source THEN shown.target_id ELSE shown.source_id END
                    WHERE shown.id=:shown AND shown.organization_id=:organization AND a.contact_id $peer
                        AND (shown.source_id=:source OR (shown.target_id=:source AND shown.target_instance_id=v.instance_id
                            AND proof.state IN ('transmitted','received','read')))
                 ) ORDER BY d.id FOR UPDATE OF d FOR SHARE OF g
                SQL;
            $params += ['peer'=>$through[0],'shown'=>$through[1]];
        } else {
            // Personal archives retain their own count and exact opening path.
            // Only the global Messages indicator excludes them.
            if ($family !== '') {
                $sql .= ' AND NOT '.ConversationDirectory::filed('p');
                $params['filer'] = $caller->actor;
            }
            $sql .= ' LIMIT 1';
        }
        return $this->db->run($sql, $params)->fetchAll(PDO::FETCH_COLUMN);
    }

    public function hasUnopened(Context $caller): bool
    {
        return (bool) $this->unopened($caller);
    }

    /** Opening a conversation at its last message also opens the earlier ones, even those outside the loaded page. */
    public function openedThrough(Context $caller, string $contact, string $message): void
    {
        foreach ($this->unopened($caller, through: [$contact, $message]) as $delivery) {
            $this->db->run('UPDATE delivery SET unopened=false, revision=revision+1 WHERE id=?', [$delivery]);
        }
    }

    // Preserve the receipt timestamp, even when opening it hours later.
    private function opened(Context $caller, string $delivery, int $revision): array
    {
        if (!$this->unopened($caller, $delivery, $revision)) throw Fault::hidden();
        $this->db->run('UPDATE delivery SET unopened=false, revision=revision+1 WHERE id=?', [$delivery]);
        return ['id'=>$delivery];
    }

    // The management transaction and receipt cover this exact set. Check
    // every grant and revision. A stale tail rolls the entire batch back.
    public function receive(Context $caller, string $delivery, int $revision, ?string $presentation = null, array $following = []): array
    {
        $entries = [strtolower($delivery)=>$revision];
        foreach ($following as $entry) {
            $id = strtolower($entry->delivery_id);
            if (!$presentation || isset($entries[$id])) throw Fault::invalid();
            $entries[$id] = $entry->expected_revision;
        }
        ksort($entries);
        foreach ($entries as $id=>$expected) $this->receiveOne($caller, $id, $expected, $presentation);
        return ['id'=>$delivery];
    }

    private function receiveOne(Context $caller, string $delivery, int $revision, ?string $presentation): array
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
