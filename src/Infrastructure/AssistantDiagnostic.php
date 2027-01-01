<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use Symfony\Component\Uid\Uuid;

/** Installation console only. Project fixed status labels, never content or credentials. */
final readonly class AssistantDiagnostic
{
    public function __construct(private Database $db) {}

    public function inspect(string $client): array
    {
        if (!Uuid::isValid($client)) throw new \InvalidArgumentException();
        $rows = $this->db->run(<<<'SQL'
            SELECT CASE
                WHEN NOT r.enabled THEN 'disabled'
                WHEN ch.consent_id IS NULL THEN 'awaiting consent'
                WHEN c.revoked_at IS NOT NULL OR g.revoked_at IS NOT NULL THEN 'withdrawn'
                WHEN u.contact_id IS NOT NULL THEN 'unavailable'
                WHEN g.id IS NULL THEN 'awaiting exchange'
                WHEN a.last_used_at IS NULL THEN 'awaiting MCP authentication'
                ELSE 'MCP authenticated' END AS connection,
                CASE WHEN ch.consent_id IS NULL THEN 'absent'
                    WHEN EXISTS (SELECT FROM active_assistant_dialogue WHERE consent_id=ch.consent_id) THEN 'granted'
                    WHEN ch.peer_allowed OR EXISTS (SELECT FROM agent_dialogue WHERE assistant_id=ch.consent_id)
                        THEN 'withdrawn'
                    ELSE 'not selected' END AS peer,
                CASE WHEN ch.events_allowed IS NOT TRUE THEN 'not selected'
                    WHEN s.id IS NULL THEN 'no personal subscription'
                    WHEN s.expires_at<=now() THEN 'expired'
                    WHEN n.accepted_at IS NOT NULL THEN 'callback accepted'
                    WHEN n.next_at IS NOT NULL THEN 'attempt pending'
                    WHEN n.attempts IS NOT NULL THEN 'attempts stopped'
                    ELSE 'subscribed' END AS wake,
                CASE WHEN m.id IS NULL THEN 'no incoming message'
                    WHEN answers.total>1 THEN 'multiple replies'
                    WHEN answers.total=1 AND m.state IN ('received','read') THEN 'reply recorded'
                    WHEN answers.total=1 THEN 'check delivery'
                    WHEN m.state IN ('received','read') THEN 'receipt recorded'
                    WHEN m.expires_at<=now() THEN 'expired'
                    WHEN m.state='recorded' THEN 'waiting for receipt'
                    ELSE 'check delivery' END AS latest
            FROM (SELECT reg.*, rp.enabled FROM assistant_registration reg
                JOIN relying_party rp ON rp.id=reg.client_id WHERE reg.client_id=?) r
            LEFT JOIN assistant_channel ch ON ch.client_id=r.client_id
            LEFT JOIN assistant_consent a ON a.id=ch.consent_id
            LEFT JOIN access_context c ON c.id=a.context_id
            LEFT JOIN unavailable_session u ON u.contact_id=ch.contact_id
            LEFT JOIN app_grant g ON g.consent_id=ch.consent_id
            LEFT JOIN assistant_subscription s ON s.consent_id=ch.consent_id AND s.stream='personal'
            LEFT JOIN LATERAL (
                SELECT msg.id,msg.expires_at,delivery.state FROM message msg
                JOIN delivery ON delivery.message_id=msg.id
                WHERE msg.target_id=ch.contact_id AND msg.source_id=r.phone_id AND NOT msg.silent
                ORDER BY msg.created_at DESC,msg.id DESC LIMIT 1
            ) m ON true
            LEFT JOIN LATERAL (
                SELECT count(*) AS total FROM (
                    SELECT 1 FROM message reply WHERE reply.in_reply_to=m.id
                        AND reply.source_id=ch.contact_id AND reply.target_id=r.phone_id
                        AND NOT reply.silent LIMIT 2
                ) relevant
            ) answers ON true
            LEFT JOIN assistant_notification n ON n.subscription_id=s.id AND n.message_id=m.id
            ORDER BY ch.consent_id DESC LIMIT 11
            SQL, [$client])->fetchAll(PDO::FETCH_ASSOC);
        $more = count($rows)>10;
        if ($more) array_pop($rows);
        return ['registered'=>(bool)$rows,'grants'=>$rows,'older_omitted'=>$more];
    }
}
