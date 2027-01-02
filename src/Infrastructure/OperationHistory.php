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

    public function summary(Context $caller, string $peer): array
    {
        $work = $this->latest($caller,$peer,false);
        $minutes = filter_var(getenv('SOHUB_PROGRESS_REMINDER_MINUTES'),FILTER_VALIDATE_INT,
            ['options'=>['min_range'=>1,'max_range'=>1440,'default'=>20]]);
        return ['ongoing'=>$work?->visible(), 'work'=>$work?->authored($caller->source,time()-60*$minutes)];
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
                        -- Expiry ends delivery, not the author's recorded commitment.
                        OR m.source_id=:source OR :writing::boolean)
                    AND p.ended_at IS NULL AND member.enabled AND host.revoked_at IS NULL
                    AND NOT EXISTS (SELECT FROM unavailable_session WHERE contact_id=p.id)
                    AND NOT EXISTS (SELECT FROM person_access WHERE actor_id=p.actor_id AND NOT usable)
            ), opening AS (
                SELECT e.*, CASE WHEN e.report->>'short' IN ('start','update') THEN e.in_reply_to ELSE e.id END AS anchor,
                    plan.id AS plan_id, plan.content #>> '{form,0,plan,title}' AS plan_title,
                    plan.content #> '{form,0,plan,lots}' AS plan_lots
                FROM events e LEFT JOIN message plan ON e.report IS NULL AND plan.id=e.in_reply_to
                    AND plan.source_id=e.target_id AND plan.target_id=e.source_id
                    AND plan.channel='session' AND plan.content #> '{form,0,plan}' IS NOT NULL
                    AND plan.content #>> '{form,0,plan,preview}' IS NULL
                WHERE plan.id IS NOT NULL OR (e.in_reply_to IS NULL AND e.report IS NOT NULL)
                    OR e.report->>'short' IN ('start','update')
                ORDER BY e.created_at DESC, e.id DESC LIMIT 1
            )
            SELECT o.anchor AS id, o.delivery, o.plan_id, o.plan_lots, o.expired, coalesce(o.plan_title,o.report->>'title') AS title,
                CASE WHEN o.plan_id IS NULL THEN o.source_id ELSE o.target_id END AS author,
                (SELECT coalesce(jsonb_agg((r.report->'lot') || jsonb_build_object(
                    'report_id',r.id,'reported_at',r.report->>'reported_at') ORDER BY r.created_at,r.id),'[]')
                 FROM events r WHERE (r.in_reply_to=o.id OR r.id=o.id)
                    AND r.report #> '{lot,position}' IS NOT NULL
                    AND (r.source_id=:source OR :writing::boolean)) AS lots,
                coalesce((SELECT r.report FROM events r WHERE r.in_reply_to=o.anchor AND r.report IS NOT NULL
                    ORDER BY r.created_at DESC, r.id DESC LIMIT 1), o.report) AS report
            -- A failed opening must not bring an earlier approval back into view.
            FROM opening o WHERE o.delivery IN ('recorded','transmitted','received','read') OR o.report->>'short' IN ('start','update')
            SQL,['context'=>$caller->id,'org'=>$caller->organization,'source'=>$caller->source,
                'peer'=>$peer,'writing'=>$writing ? 'true' : 'false'])->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;
        return new OngoingWork($row['id'],$row['author'],$row['title'],$row['plan_id'],
            $row['report'] === null ? null : json_decode($row['report'],true,flags:JSON_THROW_ON_ERROR),$row['expired'],
            $row['delivery']==='recorded',json_decode($row['lots'],true,flags:JSON_THROW_ON_ERROR),
            $row['plan_lots'] === null ? null : json_decode($row['plan_lots'],true,flags:JSON_THROW_ON_ERROR));
    }
}
