<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

// Extend only the page of contacts authorized for a retained browser view.
// Both sides of the pair are contact IDs, never mutable names or accounts.
final class ConversationDirectory
{
    // Both the directory and the inbox use the viewer's own filing, including
    // a previous address of this same conversation. Only SQL aliases enter here.
    public static function filed(string $point): string
    {
        return "EXISTS (SELECT 1 FROM session_filed f WHERE f.actor_id=:filer AND f.organization_id=$point.organization_id
            AND f.thread=coalesce((SELECT t.thread_key FROM session_thread t WHERE t.contact_id=$point.id), $point.id::text))";
    }

    public static function project(string $page, bool $continuous): string
    {
        $family = $continuous ? 'WITH family AS ('.SessionWindow::continuous().'), ' : 'WITH ';
        // Keep only authorized contact keys for this page. UNION preserves IN semantics.
        $ancestors = $continuous ? <<<'SQL'
                UNION
                SELECT p.id, f.contact, false FROM family f JOIN page p ON p.id=f.head WHERE f.contact<>f.head
            SQL : '';
        $origin = PendingReceipt::origin();
        $available = PendingReceipt::AVAILABLE;
        $recoverable = PendingReceipt::RECOVERABLE;
        return <<<SQL
            {$family}page AS ($page), viewer AS (
                SELECT id, organization_id AS org, instance_id
                FROM contact_point WHERE id=:reader AND organization_id=:workspace
            ), peers AS (
                SELECT id AS head, id AS contact, archived_at IS NULL AS current_open FROM page
                $ancestors
            ), waiting AS (
                SELECT p.head AS source_id, count(*) AS unread,
                    (array_agg(m.id ORDER BY m.created_at,m.id) FILTER (WHERE d.unopened))[1] AS first_unread_id
                FROM viewer v
                JOIN message m ON m.organization_id=v.org AND m.target_id=v.id AND NOT m.silent
                JOIN peers p ON m.source_id=p.contact
                JOIN delivery d ON d.message_id=m.id AND d.organization_id=v.org
                WHERE :receiving::boolean AND m.target_instance_id=v.instance_id
                    AND NOT EXISTS (SELECT 1 FROM host_binding b WHERE b.target_id=v.id AND b.revoked_at IS NULL)
                    AND (d.unopened OR (p.current_open AND d.state IN ('recorded','expired')
                        AND EXISTS (
                            SELECT FROM message_audit a
                            $origin
                            WHERE a.message_id=m.id AND $available
                                AND ((d.state='recorded' AND m.expires_at>statement_timestamp()
                                    AND EXISTS (SELECT FROM delivery_work w WHERE w.delivery_id=d.id))
                                    OR (m.expires_at<=statement_timestamp() AND $recoverable))
                        )))
                    AND NOT EXISTS (SELECT 1 FROM delivery_attempt a WHERE a.delivery_id=d.id)
                GROUP BY p.head
            ), latest AS (
                SELECT DISTINCT ON (p.head) p.head, pick.id
                FROM peers p CROSS JOIN viewer v
                CROSS JOIN LATERAL (
                    (SELECT m.id, coalesce(m.history_at,m.created_at) AS position_at FROM message m
                        WHERE m.organization_id=v.org AND m.source_id=v.id AND m.target_id=p.contact
                        ORDER BY coalesce(m.history_at,m.created_at) DESC, m.id DESC LIMIT 1)
                    UNION ALL
                    (SELECT m.id, coalesce(m.history_at,m.created_at) AS position_at FROM message m
                        WHERE m.organization_id=v.org AND m.source_id=p.contact AND m.target_id=v.id
                        ORDER BY coalesce(m.history_at,m.created_at) DESC, m.id DESC LIMIT 1)
                ) pick
                ORDER BY p.head, pick.position_at DESC, pick.id DESC
            )
            SELECT p.*, coalesce(w.unread, 0) AS unread, w.first_unread_id,
                CASE WHEN last.id IS NOT NULL THEN json_strip_nulls(json_build_object(
                    'id', last.id, 'created_at', to_char(last.created_at, 'YYYY-MM-DD"T"HH24:MI:SS"Z"'),
                    'direction', CASE WHEN last.source_id=v.id OR
                        (last.observed_as='local' AND d.state IN ('transmitted','received','read'))
                        THEN 'outgoing' ELSE 'incoming' END,
                    'literal', CASE WHEN summary.label IS NOT NULL AND
                        (last.source_id=v.id OR d.state IN ('transmitted','received','read')) THEN true END,
                    'text', CASE WHEN last.source_id=v.id OR d.state IN ('transmitted','received','read')
                        THEN left(coalesce(summary.label,last.content->>'text'),120) END
                )) END AS preview
            FROM page p CROSS JOIN viewer v
            LEFT JOIN waiting w ON w.source_id=p.id
            LEFT JOIN latest ON latest.head=p.id
            LEFT JOIN message last ON last.organization_id=v.org AND last.id=latest.id
            LEFT JOIN message proposal ON proposal.organization_id=v.org AND proposal.id=last.in_reply_to
                AND proposal.source_id=last.target_id AND proposal.target_id=v.id AND last.source_id=v.id
                AND EXISTS (SELECT 1 FROM delivery visible WHERE visible.message_id=proposal.id
                    AND visible.organization_id=v.org AND visible.state IN ('transmitted','received','read'))
            LEFT JOIN delivery d ON d.organization_id=v.org AND d.message_id=last.id
            CROSS JOIN LATERAL (SELECT CASE
                    WHEN last.content#>>'{form,0,plan,title}' IS NOT NULL AND last.content->>'caption' IS DISTINCT FROM 'true'
                        THEN (last.content#>>'{form,0,plan,title}') ||
                            CASE WHEN last.content#>>'{form,0,plan,version}'='1' THEN ''
                                 ELSE ' · v' || (last.content#>>'{form,0,plan,version}') END
                    WHEN last.content#>>'{answers,0,id}'='decision'
                        AND last.content#>>'{answers,0,values,0}'='GO'
                        AND proposal.content#>>'{form,0,plan,title}' IS NOT NULL
                        AND last.content->>'text'=(proposal.content#>>'{form,0,label}') || ': "GO"'
                        THEN 'GO · ' || (proposal.content#>>'{form,0,plan,title}') ||
                            CASE WHEN proposal.content#>>'{form,0,plan,version}'='1' THEN ''
                                 ELSE ' · v' || (proposal.content#>>'{form,0,plan,version}') END
                END AS label) summary
            ORDER BY p.id DESC
            SQL;
    }
}
