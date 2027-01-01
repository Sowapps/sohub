<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure\Queue;

use PDO;
use Sowapps\SoHub\Infrastructure\{CurrentAccess, Database};

/**
 * Keep legacy phone messages and accepted form answers alive during a queue hold.
 *
 * A busy agent or an unrecognized terminal can hold the queue
 * for longer without any decision by the sender. Only messages never handed to a host qualify, and
 * never beyond a day after acceptance or beyond the access of either side. A text the relay has
 * already declined on a free session is not held, so that it cannot block the following ones.
 */
final readonly class HeldMessages
{
    private const string ELIGIBLE = <<<'SQL'
        SELECT m.id, least(m.created_at + interval '24 hours', h.expires_at) AS ceiling, h.id AS host
        FROM delivery d
        JOIN message m ON m.id = d.message_id
        JOIN contact_point p ON p.id = m.target_id AND p.ended_at IS NULL AND p.instance_id = m.target_instance_id
        JOIN host_binding b ON b.target_id = p.id AND b.instance_id = p.instance_id AND b.revoked_at IS NULL
        JOIN access_context h ON h.id = b.context_id AND h.revoked_at IS NULL AND h.expires_at > clock_timestamp()
        JOIN message_audit audit ON audit.message_id = m.id
        JOIN access_context sender ON sender.id = audit.context_id AND SENDER_ALIVE
        JOIN allowed_contact g ON g.context_id = sender.id AND g.contact_id = m.target_id
        JOIN contact_point origin ON origin.id = m.source_id AND origin.ended_at IS NULL
        LEFT JOIN device ON device.id = origin.device_id
        WHERE d.state = 'recorded' AND m.channel IN ('web', 'phone') AND m.expires_at > clock_timestamp()
            AND isfinite(m.expires_at) AND m.message_expires_at IS NULL
            AND NOT jsonb_exists(m.content, 'operation')
            AND NOT EXISTS (SELECT FROM agent_task_notice n WHERE n.message_id=m.id)
            AND device.revoked_at IS NULL
            AND NOT EXISTS (SELECT 1 FROM delivery_attempt a
                WHERE a.delivery_id = d.id AND a.outcome IS DISTINCT FROM 'deferred')
            AND NOT (EXISTS (SELECT 1 FROM delivery_attempt a WHERE a.delivery_id = d.id)
                AND EXISTS (SELECT 1 FROM session_activity s WHERE s.contact_id = p.id AND s.instance_id = p.instance_id
                    AND s.state = 'idle' AND s.observed_at > clock_timestamp() - interval '15 seconds'))
        SQL;

    public function __construct(private Database $db) {}

    private static function eligible(): string
    {
        return str_replace('SENDER_ALIVE', CurrentAccess::alive('sender'), self::ELIGIBLE);
    }

    /** Called by the worker. Renews short deadlines only, in small steps. */
    public function tick(): int
    {
        return $this->db->run('WITH held AS ('.self::eligible().<<<'SQL'
             AND m.expires_at < clock_timestamp() + interval '5 minutes')
            UPDATE message m SET requested_until = coalesce(m.requested_until, m.expires_at),
                expires_at = date_trunc('second', least(clock_timestamp() + interval '15 minutes', held.ceiling))
            FROM held WHERE held.id = m.id AND m.withdrawn_at IS NULL
                AND m.expires_at > clock_timestamp()
                AND date_trunc('second', least(clock_timestamp() + interval '15 minutes', held.ceiling)) > m.expires_at
            SQL)->rowCount();
    }

    /**
     * Called by an operator command for one live session, by its exact displayed name.
     *
     * @return array{messages:int,until:?string}|null null when the name does not select exactly one session
     */
    public function extend(string $name, string $request, bool $apply): ?array
    {
        return $this->db->transaction(function () use ($name, $request, $apply): ?array {
            $this->db->run("SET LOCAL lock_timeout = '2s'");
            $contacts = $this->db->run(<<<'SQL'
                SELECT p.id FROM contact_point p
                JOIN host_binding b ON b.target_id = p.id AND b.instance_id = p.instance_id AND b.revoked_at IS NULL
                JOIN access_context h ON h.id = b.context_id AND h.revoked_at IS NULL AND h.expires_at > clock_timestamp()
                WHERE p.name = ? AND p.ended_at IS NULL FOR SHARE OF p, b
                SQL, [$name])->fetchAll(PDO::FETCH_COLUMN);
            if (count($contacts) !== 1) {
                return null;
            }
            $held = $this->db->run('SELECT * FROM ('.self::eligible().' AND m.target_id = ? FOR UPDATE OF d, m) held',
                [$contacts[0]])->fetchAll(PDO::FETCH_ASSOC);
            if ($apply) {
                foreach ($held as $index => $row) {
                    $changed = $this->db->run(<<<'SQL'
                        UPDATE message SET requested_until = coalesce(requested_until, expires_at),
                            expires_at = greatest(expires_at, date_trunc('second', ?::timestamptz))
                            WHERE id = ? AND expires_at > clock_timestamp()
                        SQL, [$row['ceiling'], $row['id']])->rowCount();
                    if (!$changed) unset($held[$index]);
                }
            }
            if (!$held) {
                return ['messages' => 0, 'until' => null];
            }
            $until = min(array_column($held, 'ceiling'));
            if ($apply) {
                $this->db->run('INSERT INTO management_receipt (context_id, request_id, operation, intent, result)
                    VALUES (?, ?, ?, ?, ?)', [reset($held)['host'], $request, 'queue.extend',
                    json_encode(['contact' => $contacts[0]], JSON_THROW_ON_ERROR),
                    json_encode(['messages' => count($held)], JSON_THROW_ON_ERROR)]);
            }
            return ['messages' => count($held), 'until' => $until];
        });
    }
}
