<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use Sowapps\SoHub\Application\{Context,OngoingWork};

/** Resolve the newest opening before checking closure. Older work stays in history. */
final readonly class OperationHistory
{
    public function __construct(private Database $db) {}

    public function forWrite(Context $caller, string $peer): ?OngoingWork
    {
        // Serialize both directions, including simultaneous device declarations.
        $pair = [$caller->source,$peer];
        sort($pair);
        $this->db->run('SELECT pg_advisory_xact_lock(hashtextextended(?, 2))',[implode('',$pair)]);
        return $this->latest($caller,$peer,true);
    }

    public function visible(Context $caller, string $peer): ?array
    {
        return $this->latest($caller,$peer,false)?->visible();
    }

    // Called only for a delivery authorized at wake time. Classify that report,
    // even if another one arrived while the device was offline.
    public function alertPhase(array $message): ?string
    {
        if ($message['observed_as'] !== null) return null;
        $state = json_decode($message['content'],true,flags:JSON_THROW_ON_ERROR)['operation']['state'] ?? null;
        if (in_array($state,['completed','failed','cancelled'],true)) return 'result';
        if (!in_array($state,['running','waiting'],true)) return null;
        if (!$message['in_reply_to']) return 'start';

        // A standalone operation starts at its root. A plan starts at the
        // first report replying to GO, never at the approval itself.
        $earlier = $this->db->run(<<<'SQL'
            SELECT 1 FROM message
            WHERE organization_id=? AND source_id=? AND target_id=?
                AND observed_as IS NULL AND jsonb_exists(content,'operation')
                AND (id=? OR in_reply_to=?) AND (created_at,id) < (?,?)
            LIMIT 1
            SQL,[$message['organization_id'],$message['source_id'],$message['target_id'],
                $message['in_reply_to'],$message['in_reply_to'],$message['created_at'],$message['id']])->fetchColumn();
        return $earlier ? 'progress' : 'start';
    }

    private function latest(Context $caller, string $peer, bool $writing): ?OngoingWork
    {
        // On reads use the same live peer and body visibility as history, independent
        // of search, cursor and archived segments. Writes also see pending reports.
        $row = $this->db->run(<<<'SQL'
            WITH events AS MATERIALIZED (
                SELECT m.id, m.source_id, m.target_id, m.created_at, m.in_reply_to,
                    d.state AS delivery, m.expires_at <= statement_timestamp() AS expired,
                    (m.content->'operation') || jsonb_build_object('report_id',m.id,'reported_at',
                        to_char(m.created_at AT TIME ZONE 'UTC','YYYY-MM-DD"T"HH24:MI:SS"Z"')) AS report
                FROM message m
                JOIN delivery_status d ON d.message_id=m.id AND d.organization_id=m.organization_id
                JOIN allowed_contact a ON a.context_id=:context AND a.contact_id=:peer
                JOIN contact_point p ON p.id=a.contact_id AND p.organization_id=m.organization_id
                JOIN membership member ON member.actor_id=p.actor_id AND member.organization_id=p.organization_id
                LEFT JOIN device host ON host.id=p.device_id
                WHERE m.organization_id=:org AND m.observed_as IS NULL
                    AND ((m.source_id=:source AND m.target_id=:peer)
                        OR (m.source_id=:peer AND m.target_id=:source))
                    AND (jsonb_exists(m.content,'operation')
                        OR (m.content #>> '{answers,0,id}'='decision' AND m.content #>> '{answers,0,values,0}'='GO'))
                    AND (d.state IN ('transmitted','received','read')
                        OR ((m.source_id=:source OR :writing::boolean)
                            AND (d.state='recorded' OR m.in_reply_to IS NULL OR jsonb_exists(m.content,'answers'))))
                    AND p.ended_at IS NULL AND member.enabled AND host.revoked_at IS NULL
                    AND NOT EXISTS (SELECT FROM unavailable_session WHERE contact_id=p.id)
                    AND NOT EXISTS (SELECT FROM person_access WHERE actor_id=p.actor_id AND NOT usable)
            ), opening AS (
                SELECT e.*, plan.id AS plan_id, plan.content #>> '{form,0,plan,title}' AS plan_title
                FROM events e LEFT JOIN message plan ON e.report IS NULL AND plan.id=e.in_reply_to
                    AND plan.source_id=e.target_id AND plan.target_id=e.source_id
                    AND plan.channel='session' AND plan.content #> '{form,0,plan}' IS NOT NULL
                WHERE plan.id IS NOT NULL OR (e.in_reply_to IS NULL AND e.report IS NOT NULL)
                ORDER BY e.created_at DESC, e.id DESC LIMIT 1
            )
            SELECT o.id, o.delivery, o.plan_id, o.expired, coalesce(o.plan_title,o.report->>'title') AS title,
                CASE WHEN o.plan_id IS NULL THEN o.source_id ELSE o.target_id END AS author,
                coalesce((SELECT r.report FROM events r WHERE r.in_reply_to=o.id AND r.report IS NOT NULL
                    ORDER BY r.created_at DESC, r.id DESC LIMIT 1), o.report) AS report
            -- A failed opening must not bring an earlier approval back into view.
            FROM opening o WHERE o.delivery IN ('recorded','transmitted','received','read')
            SQL,['context'=>$caller->id,'org'=>$caller->organization,'source'=>$caller->source,
                'peer'=>$peer,'writing'=>$writing ? 'true' : 'false'])->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;
        return new OngoingWork($row['id'],$row['author'],$row['title'],$row['plan_id'],
            $row['report'] === null ? null : json_decode($row['report'],true,flags:JSON_THROW_ON_ERROR),$row['expired'],
            $row['delivery']==='recorded');
    }
}
