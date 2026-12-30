<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use Sowapps\SoHub\Application\Context;
use Sowapps\SoHub\Protocol\{Contract, Fault, Operation};
use stdClass;

final readonly class SessionSharing
{
    public function __construct(private Database $db, private DirectMessages $messages) {}

    /** Use the exact contact and registering device. Neither peer supplies a recipient. */
    private static function binding(Database $db, Context $caller, stdClass $data, bool $write): array
    {
        $row = $db->run(<<<'SQL'
            SELECT s.contact_id AS id, s.mode, s.detail, s.catch_up, s.revision, s.incomplete,
                to_char(s.checked_at, 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS checked_at,
                b.instance_id, b.context_id AS host, k.issuer_id AS owner, c.id AS sender
            FROM session_sharing s
            JOIN host_binding b ON b.target_id = s.contact_id AND b.revoked_at IS NULL
            JOIN managed_credential k ON k.context_id = b.context_id AND k.kind = 'host'
            JOIN managed_credential t ON t.issuer_id = k.context_id AND t.kind = 'session'
            JOIN access_context c ON c.id = t.context_id AND c.source_id = s.contact_id
            WHERE s.contact_id = ? AND b.organization_id = ?
            SQL.($write ? ' FOR UPDATE OF s' : ' FOR SHARE OF s').' FOR SHARE OF b, k, t',
            [$data->contact_point_id, $caller->organization])->fetch(PDO::FETCH_ASSOC);
        $host = isset($data->instance);
        if (!$row || ($host && ($row['host'] !== $caller->id || $row['instance_id'] !== $data->instance))) {
            throw Fault::hidden();
        }
        $access = new CurrentAccess($db);
        $owner = $access->current(SessionWindow::viewer($db,$row['owner'],$row['id']));
        $sender = $access->current($row['sender']);
        if (!$owner->source || (!$host && ($caller->source !== $owner->source || $caller->actor !== $owner->actor))
            || !in_array(Operation::Send, $sender->operations, true)
            || array_diff(['messages.list', 'messages.receive', 'messages.inbox', 'contacts.list'],
                array_map(static fn ($op) => $op->operation(), $owner->operations))) {
            throw Fault::denied();
        }
        $access->target($owner, $row['id']);
        $access->target($sender, $owner->source);
        if (!$host) {
            $access->target($caller, $row['id']);
        }
        $policy = array_intersect_key($row, array_flip(['id', 'mode', 'detail', 'catch_up', 'revision', 'incomplete', 'checked_at']));
        return [array_filter($policy, static fn ($value) => $value !== null), $sender, $owner];
    }

    public function policy(Context $caller, stdClass $data): array
    {
        return self::binding($this->db, $caller, $data, false)[0];
    }

    public static function recipient(Database $db, Context $host, string $contact, string $instance): string
    {
        $data = (object) ['contact_point_id'=>$contact, 'instance'=>$instance];
        return self::binding($db, $host, $data, false)[2]->source;
    }

    public function update(Context $caller, stdClass $write): array
    {
        $data = $write->input;
        [$policy, $sender, $owner] = self::binding($this->db, $caller, $data, true);
        if ($policy['revision'] !== $write->expected_revision) {
            throw new Fault('stale_revision', 409, 'Review the current sharing settings.');
        }
        if (!isset($data->instance)) {
            // An older UI enabling sharing promised a one-message import.
            $count = $data->catch_up ?? ($policy['mode'] === 'explicit' && $data->mode !== 'explicit' ? 1 : $policy['catch_up']);
            $this->db->run('UPDATE session_sharing SET mode = ?, detail = ?, catch_up = ?, checked_at = NULL,
                incomplete = false, revision = revision + 1 WHERE contact_id = ?',
                [$data->mode, $data->detail, $count, $policy['id']]);
        } else {
            if ($policy['mode'] === 'explicit' || (count($data->events) > ($data->snapshot ? $policy['catch_up'] : 4))
                || ($policy['mode'] === 'demand' && (!$data->snapshot || isset($policy['checked_at'])))) {
                throw Fault::denied();
            }
            $recipient = $owner->source;
            $past = $data->snapshot && $data->events ? $this->archived($owner, $policy['id'], $data->events) : [];
            $ordered = [];
            foreach ($data->events as $event) {
                if (($event->category === 'local' && $policy['detail'] === 'final')
                    || ($event->category === 'progress' && $policy['detail'] !== 'progress')) {
                    throw Fault::denied();
                }
                Contract::text($event->text);
                if (isset($ordered[$event->id])) {
                    throw Fault::invalid();
                }
                if (isset($past[$event->id])) {
                    $prior = $past[$event->id];
                    if ($prior['observed_as'] !== $event->category || $prior['body'] !== $event->text) {
                        throw new Fault('request_conflict', 409, 'This event has already been recorded.');
                    }
                    $ordered[$event->id] = [$prior['id'], false];
                    continue;
                }
                $message = (object) [
                    'request_id' => $event->id, 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 86390),
                    'input' => (object) [
                        'target' => (object) ['kind' => 'contact_point', 'id' => $recipient],
                        'content' => (object) ['type' => 'text', 'version' => 1, 'text' => $event->text],
                    ],
                ];
                $result = $this->messages->record($sender, $message, $event->category, $data->snapshot || $event->category !== 'final');
                $ordered[$event->id] = [$result->result['id'], $result->created];
            }
            if ($data->snapshot && count($ordered)>1) {
                $this->orderSnapshot(array_reverse($ordered));
            }
            $this->db->run('UPDATE session_sharing SET checked_at = clock_timestamp(), incomplete = ? WHERE contact_id = ?',
                [$data->incomplete ? 'true' : 'false', $policy['id']]);
        }
        return $this->policy($caller, $data);
    }

    /** Reuse only received observations already visible in this exact continuous thread. */
    private function archived(Context $owner, string $contact, array $events): array
    {
        $family = SessionWindow::continuous();
        return $this->db->run(<<<SQL
            WITH family AS ($family)
            SELECT m.request_id, m.id, m.observed_as, m.content->>'text' AS body
            FROM family f JOIN message m ON m.source_id=f.contact AND m.target_id=f.source_id
                AND m.organization_id=f.organization_id
            JOIN delivery d ON d.message_id=m.id AND d.state IN ('received','read')
            WHERE f.head=:contact AND f.closed IS NOT NULL AND m.observed_as IS NOT NULL
                AND m.request_id=ANY(CAST(:events AS uuid[]))
            SQL, ['source'=>$owner->source,'context'=>$owner->id,'actor'=>$owner->actor,
                'organization'=>$owner->organization,'contact'=>$contact,
                'events'=>'{'.implode(',',array_column($events,'id')).'}'])->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
    }

    /** New older events precede their nearest known successor. Existing positions never change. */
    private function orderSnapshot(array $newestFirst): void
    {
        $next = null;
        foreach ($newestFirst as [$id, $new]) {
            if ($new && $next !== null) {
                $this->db->run(<<<'SQL'
                    UPDATE message m SET history_at=coalesce(n.history_at,n.created_at)-interval '1 microsecond'
                    FROM message n WHERE m.id=? AND n.id=? AND m.created_at>=coalesce(n.history_at,n.created_at)
                    SQL, [$id,$next]);
            }
            $next = $id;
        }
    }
}
