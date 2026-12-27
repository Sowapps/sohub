<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

// The same prefilter for directory counts and pending browser receipts.
// Only the locked sender check in WebInbox can authorize actual delivery.
final class PendingReceipt
{
    public const string ORIGIN = <<<'SQL'
        JOIN access_context origin ON origin.id=a.context_id AND origin.revoked_at IS NULL
            AND origin.organization_id=m.organization_id AND origin.actor_id=m.actor_id
            AND origin.represented_id IS NOT DISTINCT FROM m.represented_id AND origin.client_id=m.client_id
            AND origin.session_id=a.session_id AND origin.delegation_id IS NOT DISTINCT FROM a.delegation_id
            AND origin.channel=m.channel AND origin.expires_at>statement_timestamp() AND origin.source_id=m.source_id
        JOIN allowed_contact destination ON destination.context_id=origin.id AND destination.contact_id=m.target_id
        JOIN allowed_operation op ON op.context_id=origin.id AND op.operation=m.operation AND op.major=m.major
        JOIN contact_point peer ON peer.id=m.source_id AND peer.ended_at IS NULL
        JOIN membership author ON author.organization_id=peer.organization_id AND author.actor_id=peer.actor_id AND author.enabled
        LEFT JOIN device host ON host.id=peer.device_id
        SQL;

    public const string AVAILABLE = <<<'SQL'
        host.revoked_at IS NULL
        AND NOT EXISTS (SELECT FROM unavailable_session WHERE contact_id=m.source_id)
        AND NOT EXISTS (SELECT FROM person_access WHERE actor_id IN (origin.actor_id, origin.represented_id) AND NOT usable)
        SQL;

    public const string RECOVERABLE = <<<'SQL'
        m.channel = 'session' AND m.content->>'type' = 'text'
        AND EXISTS (SELECT 1 FROM managed_credential k
            WHERE k.context_id = a.context_id AND k.kind = 'session' AND k.audience = 'mcp')
        SQL;
}
