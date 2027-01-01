<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use Sowapps\SoHub\Application\Context;
use Sowapps\SoHub\Application\Directory;
use Sowapps\SoHub\Application\SowappsGuides;
use Sowapps\SoHub\Protocol\{Fault, Operation};
use stdClass;

final readonly class DirectoryQuery implements Directory
{
    public function __construct(private Database $db) {}

    public function page(Context $caller, Operation $operation, stdClass $filter, bool $web = false): array
    {
        $cursor = new PageCursor($this->db, $caller, $operation, $filter);
        $params = ['context' => $caller->id, 'query' => $filter->query ?? '', 'organization' => $caller->organization];
        $retained = $operation === Operation::Contacts && SessionWindow::requested($caller, $filter);
        if (isset($filter->filed) && !$retained) {
            throw Fault::invalid();
        }
        $capabilities = 'r.capabilities';
        if ($web && $operation === Operation::Contacts) {
            $capabilities = "r.capabilities - 'turn.steer.v1'";
            if ($caller->canChooseTiming()) {
                $params['guide_source'] = $caller->source;
                $params['guide_actor'] = $caller->actor;
                $capabilities = 'CASE WHEN r.id IN ('.CurrentAccess::GUIDANCE_TARGETS.') THEN r.capabilities'
                    ." || CASE WHEN r.capabilities @> '[\"turn.steer.v1\"]'::jsonb AND r.id IN (".CurrentAccess::NATIVE_TARGETS.")
                        THEN '[\"turn.native.v1\"]'::jsonb ELSE '[]'::jsonb END"
                    ." ELSE r.capabilities - 'turn.steer.v1' END";
                if (in_array(Operation::Configure,$caller->operations,true) && in_array(Operation::History,$caller->operations,true)) {
                    $capabilities = "($capabilities) || CASE WHEN r.id IN (".CurrentAccess::GUIDANCE_TARGETS.")
                        AND r.ended_at IS NULL AND EXISTS (SELECT FROM terminal_image i JOIN host_binding b
                        ON b.target_id=i.contact_id AND b.instance_id=i.instance_id AND b.context_id=i.host_id AND b.revoked_at IS NULL
                        WHERE i.contact_id=r.id AND i.instance_id=r.instance_id
                        AND i.announced_at>clock_timestamp()-interval '20 seconds')
                        THEN '[\"terminal.capture.v1\"]'::jsonb ELSE '[]'::jsonb END";
                    $capabilities = "($capabilities) || CASE WHEN r.id IN (".CurrentAccess::GUIDANCE_TARGETS.")
                        AND r.ended_at IS NULL THEN coalesce((SELECT '[\"terminal.cancel.v1\"]'::jsonb
                            || CASE WHEN c.draft_supported THEN '[\"terminal.draft.v1\"]'::jsonb ELSE '[]'::jsonb END
                            || CASE WHEN c.resume_supported THEN '[\"terminal.resume.v1\"]'::jsonb ELSE '[]'::jsonb END
                        FROM terminal_cancel c JOIN host_binding b
                        ON b.target_id=c.contact_id AND b.instance_id=c.instance_id AND b.context_id=c.host_id AND b.revoked_at IS NULL
                        WHERE c.contact_id=r.id AND c.instance_id=r.instance_id
                        AND c.announced_at>clock_timestamp()-interval '10 seconds'), '[]'::jsonb)
                        ELSE '[]'::jsonb END";
                }
                $capabilities = "($capabilities) || CASE WHEN r.id IN (".CurrentAccess::DOCUMENT_TARGETS.")
                    THEN '[\"documents.receive.v1\"]'::jsonb ELSE '[]'::jsonb END";
            }
        }
        // The stored name identifies a session during maintenance. Only the browser shows the client suffix.
        $name = $web && $retained ? "CASE WHEN a.client IN ('codex','claude') AND lower(r.name) !~ ('\\m' || a.client || '$')
            THEN r.name || ' ' || initcap(a.client) ELSE r.name END" : 'r.name';
        $filed = $retained ? '('.ConversationDirectory::filed('r').' OR NULL)' : 'NULL::boolean';
        // Enrollment identifies the device's purpose even after the host grant expires.
        $sessionAccess = $web ? <<<'SQL'
            CASE WHEN r.owner_id IS NULL AND EXISTS (
                SELECT FROM contact_point hp
                JOIN access_context h ON h.source_id=hp.id
                JOIN managed_credential k ON k.context_id=h.id AND k.kind='host'
                WHERE hp.device_id=r.id
            ) THEN true END
            SQL : 'NULL::boolean';
        $awaiting = $web && $retained
            ? 'CASE WHEN w.closed IS NULL AND a.contact_id IS NULL AND l.contact_id IS NOT NULL THEN true END'
            : 'NULL::boolean';
        $sql = match ($operation) {
            Operation::Devices => <<<SQL
                SELECT r.id, r.revision, r.name, $sessionAccess AS session_access,
                    (SELECT jsonb_object_agg(module, active_version) FROM device_guide
                        WHERE device_id=r.id AND r.owner_id IS NOT NULL AND active_version IS NOT NULL) AS guides,
                    CASE WHEN r.owner_id IS NULL THEN 'organization' ELSE 'person' END AS owner_kind,
                    p.report || jsonb_build_object('synced_at',
                        to_char(p.synced_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS"Z"')) AS profile
                FROM device r JOIN allowed_device g ON g.device_id = r.id
                LEFT JOIN device_profile p ON p.device_id = r.id AND r.owner_id IS NOT NULL
                WHERE r.revoked_at IS NULL AND (r.owner_id IS NULL OR r.owner_id = :person)
                SQL,
            Operation::Contacts => <<<SQL
                SELECT r.id, r.revision, $name AS name, $capabilities AS capabilities, r.availability, $filed AS filed,
                    $awaiting AS awaiting_workstation,
                    CASE WHEN a.contact_id IS NOT NULL THEN json_strip_nulls(json_build_object(
                        'client', a.client, 'server', a.server_name, 'project', a.project,
                        'workstation', CASE WHEN l.contact_id IS NOT NULL THEN true END,
                        'observed_at', to_char(a.observed_at, 'YYYY-MM-DD"T"HH24:MI:SS"Z"'),
                        'state', CASE WHEN w.closed IS NOT NULL THEN 'offline'
                            WHEN a.observed_at + interval '15 seconds' > statement_timestamp() THEN a.state
                            ELSE 'unknown' END)) END AS activity,
                    to_char(w.deadline, 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS session_until,
                    to_char(w.closed, 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS archived_at,
                    to_char(r.observed_at, 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS observed_at
                FROM contact_point r JOIN allowed_contact g ON g.contact_id = r.id
                JOIN membership m ON m.organization_id = r.organization_id AND m.actor_id = r.actor_id AND m.enabled
                LEFT JOIN device d ON d.id = r.device_id
                LEFT JOIN windows w ON w.contact=r.id
                LEFT JOIN session_activity a ON a.contact_id=w.contact AND a.instance_id=r.instance_id
                LEFT JOIN workstation_lease l ON l.contact_id=w.contact AND l.instance_id=r.instance_id
                WHERE ((r.ended_at IS NULL AND NOT EXISTS (SELECT 1 FROM unavailable_session WHERE contact_id = r.id))
                    OR w.closed IS NOT NULL) AND d.revoked_at IS NULL
                AND NOT EXISTS (SELECT 1 FROM person_access WHERE actor_id = r.actor_id AND NOT usable)
                SQL,
        };
        if ($operation === Operation::Contacts) {
            if (isset($filter->contact_point_id)) {
                $params['contact_point_id'] = $filter->contact_point_id;
                $sql .= ' AND r.id = :contact_point_id';
            }
            $windows = 'SELECT NULL::uuid AS contact, NULL::timestamptz AS deadline, NULL::timestamptz AS closed WHERE false';
            if ($retained) {
                $params['actor'] = $caller->actor;
                $params['source'] = $caller->source;
                $windows = SessionWindow::OWNED.' AND owner.actor_id=:actor AND owner.source_id=:source';
            }
            if (($filter->sessions ?? null) === 'continuous') {
                // ConversationDirectory shares this authorized family with the preview probes.
                $windows = 'SELECT contact, deadline, closed, head FROM family';
                $sql .= ' AND (w.head IS NULL OR w.head=r.id)';
            }
            $sql = 'WITH windows AS ('.$windows.') '.$sql;
        }
        if ($retained) {
            $params['filer'] = $caller->actor;
            if (isset($filter->filed)) {
                $sql .= ' AND '.$filed.($filter->filed ? ' IS NOT NULL' : ' IS NULL');
            }
        }
        if ($operation === Operation::Devices) {
            $params['person'] = $caller->represented ?? $caller->actor;
        }
        $search = $retained ? "concat_ws(' ', r.name, a.client, a.server_name, a.project)" : 'r.name';
        $sql .= ' AND g.context_id = :context AND r.organization_id = :organization'
            ." AND strpos(lower($search), lower(:query)) > 0";
        if ($caller->channel === 'assistant') {
            $table = $operation === Operation::Devices ? 'allowed_device' : 'allowed_contact';
            $column = $operation === Operation::Devices ? 'device_id' : 'contact_id';
            $sql .= " AND EXISTS (SELECT 1 FROM assistant_consent s JOIN $table original ON original.context_id = s.owner_id
                WHERE s.context_id = g.context_id AND original.$column = r.id FOR SHARE OF original)";
        }
        if ($caller->channel === 'personal') {
            $table = $operation === Operation::Devices ? 'allowed_device' : 'allowed_contact';
            $column = $operation === Operation::Devices ? 'device_id' : 'contact_id';
            $sql .= " AND EXISTS (SELECT 1 FROM personal_scope s
                JOIN managed_credential k ON k.context_id = s.context_id
                JOIN $table original ON original.context_id = k.issuer_id
                WHERE s.context_id = g.context_id AND r.id = ANY(s.targets) AND original.$column = r.id
                FOR SHARE OF original)";
        }
        if ($last = $cursor->after()) {
            $params['last'] = $last['last_id'];
            $sql .= $retained ? ' AND r.id < :last' : ' AND r.id > :last';
        }
        $params['size'] = $cursor->limit + 1;
        $sql .= ' ORDER BY r.id '.($retained ? 'DESC' : 'ASC').' LIMIT :size';
        if ($retained) {
            $params['reader'] = $caller->source;
            $params['workspace'] = $caller->organization;
            $params['receiving'] = in_array(Operation::Inbox, $caller->operations, true)
                && in_array(Operation::Receive, $caller->operations, true) ? 'true' : 'false';
            $sql = ConversationDirectory::project($sql, $filter->sessions === 'continuous');
        }
        $items = $this->db->run($sql, $params)->fetchAll(PDO::FETCH_ASSOC);
        $result = $cursor->finish($items);
        foreach ($items as $index => $item) {
            if ($operation === Operation::Devices) {
                if ($item['session_access'] === null) unset($items[$index]['session_access']);
                unset($items[$index]['guides']);
                if ($item['guides'] !== null) {
                    $versions = json_decode($item['guides'], true, flags: JSON_THROW_ON_ERROR);
                    $selected = SowappsGuides::selected($versions);
                    if ($selected) $items[$index]['guides'] = $selected;
                }
                if (isset($item['profile'])) {
                    $items[$index]['profile'] = json_decode($item['profile'], true, flags: JSON_THROW_ON_ERROR);
                } else {
                    unset($items[$index]['profile']);
                }
            }
            if (isset($item['capabilities'])) {
                $items[$index]['capabilities'] = json_decode($item['capabilities'], flags: JSON_THROW_ON_ERROR);
                if (!$web || !isset($item['first_unread_id'])) unset($items[$index]['first_unread_id']);
                foreach (['activity', 'preview'] as $name) {
                    if (isset($item[$name])) {
                        $items[$index][$name] = json_decode($item[$name], true, flags: JSON_THROW_ON_ERROR);
                    } else {
                        unset($items[$index][$name]);
                    }
                }
                if ($item['archived_at'] !== null) {
                    $items[$index]['capabilities'] = [];
                    $items[$index]['availability'] = 'offline';
                    unset($items[$index]['observed_at']);
                }
                foreach (['archived_at','session_until','observed_at','filed','awaiting_workstation'] as $name) {
                    if ($item[$name] === null) unset($items[$index][$name]);
                }
            }
        }
        return ['items' => $items] + $result;
    }
}
