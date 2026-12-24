<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

// Extend only the page of contacts authorized for a retained browser view.
// Both sides of the pair are contact IDs, never mutable names or accounts.
final class ConversationDirectory
{
    public static function project(string $page, bool $continuous): string
    {
        $family = $continuous ? 'WITH family AS ('.SessionWindow::continuous().'), ' : 'WITH ';
        $peer = $continuous ? 'IN (SELECT p.id UNION ALL SELECT contact FROM family WHERE head=p.id AND contact<>p.id)' : '=p.id';
        return <<<SQL
            {$family}page AS ($page), viewer AS (
                SELECT id, organization_id AS org, instance_id
                FROM contact_point WHERE id=:reader AND organization_id=:workspace
            ), waiting AS (
                SELECT p.id AS source_id, count(*) AS unread
                FROM viewer v
                JOIN message m ON m.organization_id=v.org AND m.target_id=v.id AND NOT m.silent
                JOIN page p ON m.source_id $peer
                JOIN delivery d ON d.message_id=m.id AND d.organization_id=v.org
                WHERE :receiving::boolean AND m.target_instance_id=v.instance_id
                    AND NOT EXISTS (SELECT 1 FROM host_binding b WHERE b.target_id=v.id AND b.revoked_at IS NULL)
                    AND (d.unopened OR (p.archived_at IS NULL AND p.id=m.source_id AND d.state IN ('recorded','expired')
                        AND ((d.state='recorded' AND m.expires_at>statement_timestamp())
                            OR (m.channel='session' AND m.expires_at<=statement_timestamp()))))
                    AND NOT EXISTS (SELECT 1 FROM delivery_attempt a WHERE a.delivery_id=d.id)
                GROUP BY p.id
            )
            SELECT p.*, coalesce(w.unread, 0) AS unread,
                CASE WHEN last.id IS NOT NULL THEN json_strip_nulls(json_build_object(
                    'id', last.id, 'created_at', to_char(last.created_at, 'YYYY-MM-DD"T"HH24:MI:SS"Z"'),
                    'direction', CASE WHEN last.source_id=v.id OR
                        (last.observed_as='local' AND d.state IN ('transmitted','received','read'))
                        THEN 'outgoing' ELSE 'incoming' END,
                    'text', CASE WHEN last.source_id=v.id OR d.state IN ('transmitted','received','read')
                        THEN left(last.content->>'text',120) END
                )) END AS preview
            FROM page p CROSS JOIN viewer v
            LEFT JOIN waiting w ON w.source_id=p.id
            LEFT JOIN LATERAL (
                (SELECT m.id, m.created_at, coalesce(m.history_at,m.created_at) AS position_at, m.source_id, m.content, m.observed_as FROM message m
                    WHERE m.organization_id=v.org AND m.source_id=v.id AND m.target_id $peer
                    ORDER BY coalesce(m.history_at,m.created_at) DESC, m.id DESC LIMIT 1)
                UNION ALL
                (SELECT m.id, m.created_at, coalesce(m.history_at,m.created_at) AS position_at, m.source_id, m.content, m.observed_as FROM message m
                    WHERE m.organization_id=v.org AND m.source_id $peer AND m.target_id=v.id
                    ORDER BY coalesce(m.history_at,m.created_at) DESC, m.id DESC LIMIT 1)
                ORDER BY position_at DESC, id DESC LIMIT 1
            ) last ON true
            LEFT JOIN delivery d ON d.organization_id=v.org AND d.message_id=last.id
            ORDER BY p.id DESC
            SQL;
    }
}
