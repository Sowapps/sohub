<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

// The same prefilter for directory counts and pending browser receipts.
// Only the locked sender check in WebInbox can authorize actual delivery.
final class PendingReceipt
{
    public static function origin(): string
    {
        $alive = CurrentAccess::alive('origin');
        return <<<SQL
        JOIN access_context origin ON origin.id=a.context_id AND origin.revoked_at IS NULL
            AND origin.organization_id=m.organization_id AND origin.actor_id=m.actor_id
            AND origin.represented_id IS NOT DISTINCT FROM m.represented_id AND origin.client_id=m.client_id
            AND origin.session_id=a.session_id AND origin.delegation_id IS NOT DISTINCT FROM a.delegation_id
            AND origin.channel=m.channel AND $alive AND origin.source_id=m.source_id
        JOIN allowed_contact destination ON destination.context_id=origin.id AND destination.contact_id=m.target_id
        JOIN allowed_operation op ON op.context_id=origin.id AND op.operation=m.operation AND op.major=m.major
        JOIN contact_point peer ON peer.id=m.source_id AND peer.ended_at IS NULL
        JOIN membership author ON author.organization_id=peer.organization_id AND author.actor_id=peer.actor_id AND author.enabled
        LEFT JOIN device host ON host.id=peer.device_id
        SQL;
    }

    public const string AVAILABLE = <<<'SQL'
        host.revoked_at IS NULL
        AND NOT EXISTS (SELECT FROM unavailable_session WHERE contact_id=m.source_id)
        AND NOT EXISTS (SELECT FROM person_access WHERE actor_id IN (origin.actor_id, origin.represented_id) AND NOT usable)
        SQL;

    // A history hint only. WebInbox locks the delivery and rechecks both parties on receipt.
    public static function retryHint(): string
    {
        $origin = self::origin();
        $available = self::AVAILABLE;
        $late = self::RECOVERABLE;
        return <<<SQL
            m.target_id=s.source AND proof.state IN ('recorded','expired')
            AND NOT EXISTS (SELECT FROM delivery_attempt t WHERE t.delivery_id=d.id)
            AND NOT EXISTS (SELECT FROM host_binding b WHERE b.target_id=m.target_id AND b.revoked_at IS NULL)
            AND EXISTS (
                SELECT FROM message_audit a
                $origin
                JOIN contact_point recipient ON recipient.id=m.target_id AND recipient.instance_id=m.target_instance_id
                WHERE a.message_id=m.id AND $available AND (
                    (proof.state='recorded' AND m.expires_at>statement_timestamp()
                        AND EXISTS (SELECT FROM delivery_work w WHERE w.delivery_id=d.id))
                    OR (m.expires_at<=statement_timestamp() AND $late)
                )
            )
            SQL;
    }

    public const string RECOVERABLE = <<<'SQL'
        m.message_expires_at IS NULL AND m.content->>'type' = 'text' AND (
            (m.channel = 'session' AND EXISTS (SELECT 1 FROM managed_credential k
                WHERE k.context_id = a.context_id AND k.kind = 'session' AND k.audience = 'mcp'))
            OR (m.channel = 'assistant' AND NOT m.silent AND EXISTS (
                SELECT FROM assistant_channel ch JOIN assistant_registration r USING (client_id)
                JOIN assistant_consent consent ON consent.id=ch.consent_id
                JOIN app_grant g ON g.consent_id=ch.consent_id AND g.revoked_at IS NULL
                WHERE ch.consent_id=a.delegation_id AND consent.context_id=a.context_id
                    AND ch.contact_id=m.source_id AND ch.client_id=m.client_id
                    AND r.organization_id=m.organization_id AND r.phone_id=m.target_id
            ))
        )
        SQL;
}
