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

    // Choose before the page boundary. An unanswered request behind a full page of ordinary
    // messages still wins. The second probe coalesces ordinary messages to their newest one.
    public function nextAlert(Context $caller, ?string $after): ?array
    {
        return $this->pending($caller, alertsOnly:true, alertsAfter:$after, questionsOnly:true)['items'][0]
            ?? $this->pending($caller, alertsOnly:true, newest:true, alertsAfter:$after)['items'][0] ?? null;
    }

    // Reading the envelope alone does not establish receipt. The authenticated
    // browser acknowledges the exact version it decoded in a second request.
    public function pending(Context $caller, ?string $peer = null, ?string $delivery = null, bool $alertsOnly = false,
        bool $newest = false, ?string $alertsAfter = null, bool $questionsOnly = false, bool $displayed = false): array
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
        $origin = PendingReceipt::origin();
        $available = PendingReceipt::AVAILABLE;
        $recoverable = PendingReceipt::RECOVERABLE;
        $question = $alertsOnly ? "jsonb_exists(m.content, 'form')" : 'false';
        $result = $alertsOnly && ($delivery || $displayed) ? InteractionState::WORK_RESULT : 'false';
        // The global receipt batch can exceed the five-row presentation
        // window. A hint selects one authorized read, never a form to display.
        $hint = $newest && !$alertsOnly
            ? "CASE WHEN NOT m.silent AND m.expires_at>statement_timestamp() AND (".InteractionState::ALERT.")
                THEN CASE WHEN jsonb_exists(m.content,'form') THEN 'reply' ELSE 'message' END END"
            : 'NULL';
        $filter = $alertsOnly ? ' AND ('.InteractionState::ALERT.')' : '';
        if ($questionsOnly) $filter .= " AND $question";
        // A deferred receipt leaves the visible notification eligible until
        // opening. This read-only check never offers the envelope again.
        $unopened = 'false';
        $lock = 'FOR UPDATE OF lock_row';
        if ($displayed) {
            if (!$alertsOnly || !$peer) throw Fault::invalid();
            if (!$questionsOnly) $filter .= " AND NOT $question";
            $unopened = "d.unopened AND d.state = 'received' AND m.expires_at > statement_timestamp()";
            $lock = '';
        }
        $bound = $alertsAfter ? ' AND d.id > ?::uuid' : '';
        $limit = $alertsOnly ? 1 : 20;
        $items = [];
        do {
            // The shared inbox starts at its newest page. Lock a page in the
            // same order as grouped receipts, even when reading backwards.
            $rows = $this->db->run(<<<SQL
                WITH page AS (
                SELECT m.*, a.context_id, a.delegation_id, a.session_id, d.id AS delivery_id, d.revision AS delivery_revision,
                    ($question) AS needs_reply, ($result) AS work_result, ($hint) AS alert_hint
                FROM delivery d JOIN message m ON m.id = d.message_id
                JOIN message_audit a ON a.message_id = m.id
                JOIN contact_point p ON p.id = m.target_id AND p.instance_id = m.target_instance_id
                LEFT JOIN delivery_work w ON w.delivery_id = d.id
                JOIN allowed_contact g ON g.context_id = ? AND g.contact_id = m.source_id
                $origin
                WHERE m.organization_id = ? AND m.target_id = ? AND m.source_id = coalesce(?::uuid, m.source_id)
                    AND $available
                    AND d.id = coalesce(?::uuid, d.id) AND (NOT m.silent OR ?::boolean)
                    AND (
                        (w.delivery_id IS NOT NULL AND d.state = 'recorded' AND m.expires_at > statement_timestamp())
                        OR ($unopened)
                        OR (?::boolean AND d.state IN ('recorded', 'expired') AND m.expires_at <= statement_timestamp()
                            AND $recoverable)
                    )
                    AND NOT EXISTS (SELECT 1 FROM host_binding b WHERE b.target_id = p.id AND b.revoked_at IS NULL)
                    AND NOT EXISTS (SELECT 1 FROM delivery_attempt t WHERE t.delivery_id = d.id)
                    AND d.id {$comparison} ?::uuid $bound $filter
                ORDER BY d.id {$direction} LIMIT $limit
                )
                SELECT page.* FROM page JOIN delivery lock_row
                    ON lock_row.id=page.delivery_id AND lock_row.revision=page.delivery_revision
                ORDER BY lock_row.id $lock
                SQL, [$caller->id, $caller->organization, $caller->source, $peer, $delivery,
                    $alertsOnly ? 'false' : 'true', $alertsOnly ? 'false' : 'true', $after,
                    ...($alertsAfter ? [$alertsAfter] : [])])->fetchAll(PDO::FETCH_ASSOC);
            if ($newest) $rows = array_reverse($rows);
            foreach ($rows as $row) {
                $after = $row['delivery_id'];
                try {
                    $point = $access->target($caller, $row['source_id']);
                    CurrentAccess::checkSender($access, $row);
                } catch (Fault $error) {
                    if (!in_array($error->status, [403, 404, 409], true)) {
                        throw $error;
                    }
                    continue;
                }
                if ($alertsOnly) {
                    // A closure may have committed while this page waited for
                    // its delivery lock. Recheck under a fresh snapshot.
                    if ($row['needs_reply'] && !$this->db->run(
                        'SELECT 1 FROM message m WHERE m.id=? AND m.expires_at>clock_timestamp() AND ('
                        .InteractionState::ALERT.')', [$row['id']])->fetchColumn()) continue;
                    $item = ['id'=>$row['delivery_id'], 'contact_point_id'=>$row['source_id'],
                        'name'=>$point['name'], 'reply'=>$row['needs_reply']];
                    if ($row['work_result'] && !$row['needs_reply']) $item['phase'] = 'result';
                    return ['items'=>[$item]];
                }
                $items[] = ['id' => $row['delivery_id'], 'revision' => $row['delivery_revision'],
                    'contact_point_id' => $row['source_id'], 'message_id' => $row['id'],
                    'text' => json_decode($row['content'], flags: JSON_THROW_ON_ERROR)->text]
                    + ($row['alert_hint'] ? ['alert'=>$row['alert_hint']] : []);
                if (count($items) === 20) break 2;
            }
        } while (count($rows) === $limit);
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
