<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use Sowapps\SoHub\Application\{Access, Context, Outcome};
use Sowapps\SoHub\Protocol\{Fault, Operation};
use stdClass;

final readonly class MessageReactions
{
    public function __construct(private Database $db, private Access $access) {}

    // Both endpoints use the same authorized pair. A session must still
    // belong to the exact device and person who registered it.
    private function viewer(Context $caller): Context
    {
        if ($caller->channel !== 'session') return $caller;
        $issuer = $this->db->run(<<<'SQL'
            SELECT h.issuer_id FROM managed_credential s
            JOIN managed_credential h ON h.context_id=s.issuer_id AND h.kind='host'
            WHERE s.context_id=? AND s.kind='session' FOR SHARE
            SQL, [$caller->id])->fetchColumn() ?: throw Fault::hidden();
        $owner = $this->access->current(SessionWindow::viewer($this->db, $issuer, $caller->source));
        if (!in_array(Operation::Reactions, $owner->operations, true)) throw Fault::hidden();
        return $owner;
    }

    // One projection per page. Absence means unavailable, [] is an eligible
    // delivered message with no reaction visible to this caller.
    public function project(Context $caller, array $ids): array
    {
        if (!$ids || !in_array(Operation::Reactions, $caller->operations, true)) return [];
        $viewer = $this->viewer($caller);
        $session = $caller->channel === 'session';
        $owned = SessionWindow::OWNED;
        $rows = $this->db->run(<<<SQL
            WITH selected AS MATERIALIZED (
                SELECT m.id, CASE WHEN m.source_id=:phone THEN m.target_id ELSE m.source_id END AS peer
                FROM message m
                JOIN delivery d ON d.message_id=m.id AND d.organization_id=m.organization_id
                JOIN contact_point src ON src.id=m.source_id AND src.actor_id=m.actor_id
                JOIN contact_point dst ON dst.id=m.target_id AND dst.instance_id=m.target_instance_id
                WHERE m.organization_id=:org AND m.id=ANY(:ids::uuid[])
                    AND :phone IN (m.source_id,m.target_id) AND :source IN (m.source_id,m.target_id)
                    AND m.operation='messages.send' AND m.major=1
                    AND m.source_id<>m.target_id AND m.represented_id IS NULL AND m.withdrawn_at IS NULL
                    AND d.state IN ('transmitted','received','read')
            ), sessions AS MATERIALIZED (
                $owned
                AND owner.actor_id=:actor AND owner.source_id=:phone AND p.organization_id=:org
                AND hp.actor_id=h.actor_id
                AND p.id IN (SELECT peer FROM selected) AND p.ended_at IS NULL
                AND (:session::uuid IS NULL OR s.id=:session)
                AND least(h.expires_at,s.expires_at)>clock_timestamp()
                AND EXISTS (SELECT FROM allowed_operation g WHERE g.context_id=s.id
                    AND g.operation='messages.send' AND g.major=1 FOR SHARE)
                AND EXISTS (SELECT FROM allowed_contact g WHERE g.context_id=s.id AND g.contact_id=:phone FOR SHARE)
                FOR SHARE
            ), people AS MATERIALIZED (
                SELECT p.id AS contact, other.expires_at AS deadline
                FROM contact_point p
                JOIN person_access person ON person.actor_id=p.actor_id AND person.usable
                JOIN access_context other ON other.actor_id=person.actor_id AND other.source_id=p.id
                JOIN allowed_contact peer ON peer.context_id=other.id AND peer.contact_id=:phone
                JOIN allowed_operation send ON send.context_id=other.id AND send.operation='messages.send' AND send.major=1
                JOIN allowed_operation history ON history.context_id=other.id AND history.operation='messages.list' AND history.major=1
                WHERE :session::uuid IS NULL AND p.id IN (SELECT peer FROM selected)
                    AND other.organization_id=:org AND other.channel IN ('web','phone')
                    AND other.represented_id IS NULL AND other.delegation_id IS NULL
                    AND other.revoked_at IS NULL AND other.expires_at>clock_timestamp()
                    AND NOT EXISTS (SELECT FROM managed_credential k WHERE k.context_id=other.id)
                    AND NOT EXISTS (SELECT FROM host_binding b WHERE b.context_id=other.id AND b.revoked_at IS NULL)
                    AND (p.device_id IS NULL OR EXISTS (SELECT FROM device WHERE id=p.device_id AND revoked_at IS NULL FOR SHARE))
                FOR SHARE
            ), locked AS MATERIALIZED (
                SELECT p.id, least(v.expires_at, grants.deadline) AS deadline
                FROM (
                    SELECT contact, max(deadline) AS deadline FROM (
                        SELECT contact, deadline FROM sessions UNION ALL SELECT contact, deadline FROM people
                    ) routes GROUP BY contact
                ) grants
                JOIN contact_point p ON p.id=grants.contact AND p.organization_id=:org AND p.ended_at IS NULL
                JOIN membership member ON member.actor_id=p.actor_id AND member.organization_id=:org AND member.enabled
                JOIN allowed_contact a ON a.contact_id=p.id AND a.context_id=:viewer
                JOIN access_context v ON v.id=a.context_id
                FOR SHARE OF a,p,member,v
            ), live AS MATERIALIZED (
                -- A row lock can outlast either credential without changing the row.
                -- Check once per pair after locking, before attaching either side.
                SELECT id FROM locked WHERE deadline>clock_timestamp()
            )
            SELECT m.id, r.source_id=:source AS mine, r.revision, r.emojis, r.comment
            FROM selected m JOIN live ON live.id=m.peer
            LEFT JOIN message_reaction r ON r.message_id=m.id AND r.organization_id=:org
                AND r.source_id IN (:phone,m.peer) AND (r.source_id=:source OR r.emojis<>'[]'::jsonb)
            ORDER BY mine DESC
            SQL, ['ids'=>'{'.implode(',', $ids).'}', 'org'=>$caller->organization, 'viewer'=>$viewer->id,
                'phone'=>$viewer->source, 'actor'=>$viewer->actor, 'source'=>$caller->source,
                'session'=>$session ? $caller->id : null]);
        $visible = [];
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $visible[$row['id']] ??= [];
            if ($row['revision'] === null) continue;
            $entry = ['mine'=>$row['mine'], 'revision'=>$row['revision'],
                'emojis'=>json_decode($row['emojis'], true, flags:JSON_THROW_ON_ERROR)];
            if (isset($row['comment'])) $entry['comment'] = $row['comment'];
            $visible[$row['id']][] = $entry;
        }
        return $visible;
    }

    public function read(Context $caller, string $id): array
    {
        $entries = $this->project($caller, [$id])[$id] ?? throw Fault::hidden();
        return ['id'=>$id, 'reactions'=>$entries];
    }

    public function replace(Context $caller, stdClass $write): Outcome
    {
        if (!in_array(Operation::React, $caller->operations, true)) throw Fault::denied();
        $input = $write->input;
        $id = $input->message_id;
        $request = $write->request_id;
        $this->db->run('SELECT pg_advisory_xact_lock(hashtextextended(?,0))', ['react:'.$caller->source.$request]);
        // Lock the parent first, even for an initial reaction. Read the
        // committed revision and grants in a fresh statement after waiting.
        $this->db->run(<<<'SQL'
            SELECT d.id FROM delivery d JOIN message m ON m.id=d.message_id
            WHERE m.organization_id=? AND m.id=? AND ? IN (m.source_id,m.target_id)
            FOR UPDATE OF d FOR SHARE OF m
            SQL, [$caller->organization, $id, $caller->source]);
        $result = $this->read($caller, $id);
        $seconds = $this->db->run('SELECT extract(epoch FROM (?::timestamptz-clock_timestamp()))',
            [$write->expires_at])->fetchColumn();
        if ($seconds <= 0) throw new Fault('expired', 410, 'The request has expired.');
        if ($seconds > 300) throw Fault::invalid();

        $revision = $write->expected_revision;
        $comment = $input->comment ?? null;
        $intent = hash('sha256', json_encode([$id, $write->expires_at, $revision, $input->emojis, $comment], JSON_THROW_ON_ERROR));
        $old = $this->db->run('SELECT intent FROM message_reaction_request WHERE source_id=? AND request_id=?',
            [$caller->source, $request])->fetchColumn();
        $mine = $result['reactions'][0]['mine'] ?? false;
        if ($old !== false) {
            if ($old !== $intent) throw new Fault('request_conflict', 409, 'This request already has a different intent.');
            if ($mine && $result['reactions'][0]['revision'] > $revision+1) $result['superseded'] = true;
            return new Outcome($result, $request);
        }
        if ($revision !== ($mine ? $result['reactions'][0]['revision'] : 0)) {
            throw new Fault('stale_revision', 409, 'Review your current reaction.');
        }
        $this->db->run(<<<'SQL'
            INSERT INTO message_reaction (organization_id,message_id,source_id,revision,emojis,comment)
            VALUES (?,?,?,?,?,?) ON CONFLICT (message_id,source_id) DO UPDATE
            SET revision=excluded.revision, emojis=excluded.emojis, comment=excluded.comment
            SQL, [$caller->organization, $id, $caller->source, $revision+1, json_encode($input->emojis, JSON_THROW_ON_ERROR), $comment]);
        $this->db->insert(<<<'SQL'
            INSERT INTO message_reaction_request (id,message_id,source_id,request_id,intent,expires_at)
            VALUES (:id,:message,:source,:request,:intent,:expires)
            SQL, ['message'=>$id, 'source'=>$caller->source, 'request'=>$request, 'intent'=>$intent, 'expires'=>$write->expires_at]);
        $entry = ['mine'=>true, 'revision'=>$revision+1, 'emojis'=>$input->emojis];
        if ($comment !== null) $entry['comment'] = $comment;
        array_splice($result['reactions'], 0, $mine ? 1 : 0, [$entry]);
        return new Outcome($result, $request, true);
    }
}
