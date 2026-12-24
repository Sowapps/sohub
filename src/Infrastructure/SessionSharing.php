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
    private function binding(Context $caller, stdClass $data, bool $write): array
    {
        $row = $this->db->run(<<<'SQL'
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
        $access = new CurrentAccess($this->db);
        $owner = $access->current(SessionWindow::viewer($this->db,$row['owner'],$row['id']));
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
        return [array_filter($policy, static fn ($value) => $value !== null), $sender, $owner->source];
    }

    public function policy(Context $caller, stdClass $data): array
    {
        return $this->binding($caller, $data, false)[0];
    }

    public function update(Context $caller, stdClass $write): array
    {
        $data = $write->input;
        [$policy, $sender, $recipient] = $this->binding($caller, $data, true);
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
            foreach ($data->events as $event) {
                if (($event->category === 'local' && $policy['detail'] === 'final')
                    || ($event->category === 'progress' && $policy['detail'] !== 'progress')) {
                    throw Fault::denied();
                }
                Contract::text($event->text);
                $message = (object) [
                    'request_id' => $event->id, 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 86390),
                    'input' => (object) [
                        'target' => (object) ['kind' => 'contact_point', 'id' => $recipient],
                        'content' => (object) ['type' => 'text', 'version' => 1, 'text' => $event->text],
                    ],
                ];
                $this->messages->record($sender, $message, $event->category, $data->snapshot || $event->category !== 'final');
            }
            $this->db->run('UPDATE session_sharing SET checked_at = clock_timestamp(), incomplete = ? WHERE contact_id = ?',
                [$data->incomplete ? 'true' : 'false', $policy['id']]);
        }
        return $this->policy($caller, $data);
    }
}
