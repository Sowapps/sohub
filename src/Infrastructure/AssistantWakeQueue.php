<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use Sowapps\SoHub\Protocol\Fault;

final readonly class AssistantWakeQueue
{
    public function __construct(private Database $db, private AssistantSubscriptions $subscriptions) {}

    // Select live incoming references only. The subscription itself carries
    // the exact endpoints, so outgoing notes can never wake their author.
    private const string CANDIDATE = <<<'SQL'
        SELECT s.id, s.stream, s.sealed, c.id AS context, event.message_id,
            to_char(event.created_at,'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS occurred, event.delivery_id
        FROM assistant_subscription s
        JOIN assistant_channel ch ON ch.consent_id=s.consent_id AND ch.events_allowed
        JOIN assistant_registration r ON r.client_id=ch.client_id
        JOIN assistant_consent a ON a.id=s.consent_id
        JOIN access_context c ON c.id=a.context_id AND c.revoked_at IS NULL AND c.source_id=ch.contact_id
        JOIN LATERAL (
            SELECT m.id AS message_id, m.created_at, d.id AS delivery_id
            FROM message m JOIN delivery d ON d.message_id=m.id
            WHERE s.stream='personal' AND m.target_id=ch.contact_id AND m.source_id=r.phone_id
                AND m.created_at>=s.starts_at AND d.state='recorded' AND NOT m.silent AND m.expires_at>now()
            UNION ALL
            SELECT n.id, n.created_at, NULL::uuid
            FROM agent_dialogue_message n JOIN agent_dialogue g ON g.id=n.dialogue_id AND g.revoked_at IS NULL
            WHERE s.stream='peer' AND n.dialogue_id=ch.dialogue_id AND n.source_id=r.peer_id
                AND n.created_at>=s.starts_at AND n.requested_at IS NULL AND n.expires_at>now()
        ) event ON true
        LEFT JOIN assistant_notification log ON log.subscription_id=s.id AND log.message_id=event.message_id
        WHERE s.expires_at>now() AND (log.message_id IS NULL OR (log.next_at<=now() AND log.attempts<?::int))
        ORDER BY event.created_at, event.message_id LIMIT 1 FOR UPDATE OF s SKIP LOCKED
        SQL;

    private function claim(): ?array
    {
        $row = $this->db->run(self::CANDIDATE,[$this->subscriptions->settings->maxAttempts])->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;
        $entry = [$row['id'],$row['message_id']];
        try {
            $caller = (new CurrentAccess($this->db))->current($row['context']);
            if (!in_array($row['stream'],$this->subscriptions->streams($caller),true)) throw Fault::denied();
            if ($row['delivery_id'] && !(new WebInbox($this->db))->pending($caller,delivery:$row['delivery_id'])['items']) {
                throw Fault::denied();
            }
        } catch (Fault $error) {
            if (!in_array($error->status,[403,404],true)) throw $error;
            $this->db->run('INSERT INTO assistant_notification (subscription_id,message_id) VALUES (?,?)
                ON CONFLICT (subscription_id,message_id) DO UPDATE SET next_at=NULL',$entry);
            return null;
        }
        // A crash leaves a bounded lease. Delivery never runs inside a transaction retry.
        $policy = $this->subscriptions->settings;
        $row['attempts'] = $this->db->run(<<<'SQL'
            INSERT INTO assistant_notification (subscription_id,message_id,attempts,next_at)
            VALUES (?,?,1,CASE WHEN ?::int>1 THEN now()+make_interval(secs=>?) END)
            ON CONFLICT (subscription_id,message_id) DO UPDATE SET attempts=assistant_notification.attempts+1,
                next_at=CASE WHEN assistant_notification.attempts+1<?::int THEN now()+make_interval(secs=>?) END
            RETURNING attempts
            SQL, [...$entry,$policy->maxAttempts,$policy->leaseSeconds,$policy->maxAttempts,$policy->leaseSeconds])->fetchColumn();
        return $row;
    }

    public function tick(): void
    {
        // Expiry removes the destination and signing material. Keep the stream
        // boundary and accepted IDs for a verified renewal of the same endpoint.
        // Withdrawal and unsubscribe still remove the whole row and receipts.
        $this->db->run("UPDATE assistant_subscription SET sealed='' WHERE expires_at<=now() AND sealed<>''");
        $job = $this->db->transaction(fn () => $this->claim());
        if (!$job) return;
        $status = $this->subscriptions->send($job);
        $accepted = $status>=200 && $status<300;
        $policy = $this->subscriptions->settings;
        $retry = ($status===0 || $status>=500 || in_array($status,[408,429],true)) && $job['attempts']<$policy->maxAttempts;
        $this->db->run('UPDATE assistant_notification SET http_status=?,
            accepted_at=CASE WHEN ?::boolean THEN now() END,
            next_at=CASE WHEN ?::boolean THEN now()+make_interval(secs=>?) END
            WHERE subscription_id=? AND message_id=? AND attempts=?',
            [$status,$accepted?'true':'false',$retry?'true':'false',$policy->retryDelay($job['attempts']),
                $job['id'],$job['message_id'],$job['attempts']]);
        if ($status===410) $this->db->run('DELETE FROM assistant_subscription WHERE id=? AND sealed=?',
            [$job['id'],$job['sealed']]);
    }
}
