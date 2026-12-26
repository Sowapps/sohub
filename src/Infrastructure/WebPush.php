<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use Sowapps\SoHub\Application\Context;
use Sowapps\SoHub\Application\PushSubscriptions;
use Sowapps\SoHub\Protocol\Fault;
use Sowapps\SoHub\Protocol\Operation;

final readonly class WebPush implements PushSubscriptions
{
    public function __construct(private Database $db, private PushSender $sender, private string $secret)
    {
        if (strlen($secret) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new \InvalidArgumentException('Invalid push endpoint key.');
        }
    }

    public static function configured(Database $db): ?self
    {
        if (!$path = getenv('SOHUB_PUSH_PEM')) {
            return null;
        }
        return new self($db, new PushSender(file_get_contents($path), (string) getenv('SOHUB_PUSH_CONTACT')),
            base64_decode((string) getenv('SOHUB_PUSH_KEY'), true));
    }

    private function authorized(string $context): Context
    {
        $caller = (new CurrentAccess($this->db))->current($context);
        foreach ([Operation::Inbox, Operation::Receive, Operation::History, Operation::Contacts] as $op) {
            if (!in_array($op, $caller->operations, true)) {
                throw Fault::denied();
            }
        }
        return $caller;
    }

    // A fresh permission incident of one exact, current, open session this caller
    // owns and is authorized to see. Anything else, including a cleared state, is no alert.
    private function intervention(Context $caller, string $skip = '{}', ?string $only = null): ?array
    {
        if (!$caller->source || $caller->represented || $caller->delegation
            || !in_array($caller->channel, ['web', 'phone'], true)) {
            return null;
        }
        return $this->db->run('WITH owned AS ('.SessionWindow::OWNED.') '.<<<'SQL'
            SELECT o.contact, a.intervention FROM owned o
            JOIN allowed_contact g ON g.contact_id = o.contact
            JOIN session_activity a ON a.contact_id = o.contact AND a.instance_id = o.instance_id
            WHERE g.context_id = ? AND o.organization_id = ? AND o.actor_id = ? AND o.source_id = ?
                AND o.closed IS NULL AND a.state = 'permission' AND a.intervention IS NOT NULL
                AND a.observed_at >= statement_timestamp() - interval '15 seconds'
                AND a.intervention <> ALL(?::uuid[]) AND a.intervention = coalesce(?::uuid, a.intervention)
            ORDER BY a.observed_at DESC, a.intervention LIMIT 1
            SQL, [$caller->id, $caller->organization, $caller->actor, $caller->source, $skip, $only])->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function change(string $context, string $action, string $endpoint): array
    {
        return $this->db->transaction(function () use ($context, $action, $endpoint) {
            $caller = $this->authorized($context);
            $id = hash('sha256', $endpoint);
            $params = [$id, $context];
            if ($action === 'status') {
                return ['key' => $this->sender->public, 'enabled' => (bool) $this->db->run(
                    'SELECT 1 FROM web_push WHERE fingerprint = ? AND context_id = ?', $params)->fetchColumn()];
            }
            if (!PushSender::origin($endpoint)) {
                throw Fault::invalid();
            }
            if ($action === 'enable') {
                $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
                $sealed = base64_encode($nonce.sodium_crypto_secretbox($endpoint, $nonce, $this->secret));
                $this->db->run('INSERT INTO web_push (fingerprint, context_id, sealed_endpoint) VALUES (?, ?, ?)
                    ON CONFLICT (fingerprint) DO UPDATE SET context_id = excluded.context_id,
                    sealed_endpoint = excluded.sealed_endpoint, last_delivery = NULL,
                    waking_for_intervention = false,
                    announced = CASE WHEN web_push.context_id = excluded.context_id
                        THEN web_push.announced ELSE ARRAY[]::uuid[] END,
                    last_intervention = CASE WHEN web_push.context_id = excluded.context_id
                        THEN web_push.last_intervention END', [$id, $context, $sealed]);
            } elseif ($action === 'disable') {
                $this->db->run('DELETE FROM web_push WHERE fingerprint = ? AND context_id = ?', $params);
            } elseif ($action === 'wake') {
                if ($this->db->run('UPDATE web_push SET quota_wake = false WHERE fingerprint = ? AND context_id = ? AND quota_wake',
                    $params)->rowCount()) {
                    return ['view' => $context, 'quota' => true];
                }
                $state = $this->db->run('SELECT last_delivery, last_intervention, waking_for_intervention FROM web_push
                    WHERE fingerprint = ? AND context_id = ? FOR SHARE', $params)->fetch(PDO::FETCH_ASSOC) ?: [];
                $delivery = $state['last_delivery'] ?? null;
                if ($state['waking_for_intervention'] ?? false) {
                    $alert = $this->intervention($caller, only: $state['last_intervention']);
                    return $alert ? ['view' => $context, 'contact' => $alert['contact'], 'intervention' => true] : [];
                }
                if ($delivery && $item = (new WebInbox($this->db))->pending($caller, delivery: $delivery, alertsOnly: true)['items'][0] ?? null) {
                    return ['view' => $context, 'contact' => $item['contact_point_id']];
                }
            } else {
                throw Fault::invalid();
            }
            return [];
        });
    }

    /** Wake every subscribed device of one person. The page then reads the current value. */
    public function quota(string $actor, ?callable $transport = null): int
    {
        $rows = $this->db->run('UPDATE web_push w SET quota_wake = true FROM access_context c
            WHERE c.id = w.context_id AND c.actor_id = ? AND c.represented_id IS NULL
                AND c.revoked_at IS NULL AND c.expires_at > clock_timestamp()
            RETURNING w.fingerprint, w.sealed_endpoint', [$actor])->fetchAll(PDO::FETCH_ASSOC);
        $sent = 0;
        foreach ($rows as $row) {
            $raw = base64_decode($row['sealed_endpoint'], true);
            $endpoint = sodium_crypto_secretbox_open(substr($raw, 24), substr($raw, 0, 24), $this->secret);
            if ($endpoint && hash_equals(hash('sha256', $endpoint), $row['fingerprint'])) {
                $status = ($transport ?? $this->sender->send(...))($endpoint);
                $sent += (int) ($status >= 200 && $status < 300);
                if (in_array($status, [404, 410], true)) {
                    $this->db->run('DELETE FROM web_push WHERE fingerprint = ? AND quota_wake', [$row['fingerprint']]);
                } elseif ($status < 200 || $status >= 300) {
                    $this->db->run('UPDATE web_push SET quota_wake = false WHERE fingerprint = ?', [$row['fingerprint']]);
                }
            }
        }
        return $sent;
    }

    public function tick(?callable $transport = null): bool
    {
        $job = $this->db->transaction(function () {
            $row = $this->db->run("SELECT w.* FROM web_push w JOIN access_context c ON c.id = w.context_id
                WHERE w.next_check <= clock_timestamp() AND c.revoked_at IS NULL AND c.expires_at > clock_timestamp()
                AND (EXISTS (SELECT 1 FROM message m JOIN delivery d ON d.message_id = m.id
                    JOIN delivery_work q ON q.delivery_id = d.id WHERE m.target_id = c.source_id AND NOT m.silent)
                    OR EXISTS (SELECT 1 FROM session_activity a JOIN allowed_contact g ON g.contact_id = a.contact_id
                        WHERE g.context_id = c.id AND a.state = 'permission' AND a.intervention IS NOT NULL
                        AND a.intervention <> ALL(w.announced)
                        AND a.observed_at >= statement_timestamp() - interval '15 seconds'))
                ORDER BY next_check LIMIT 1 FOR UPDATE OF w SKIP LOCKED")->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return null;
            }
            $this->db->run("UPDATE web_push SET next_check = now() + interval '10 seconds' WHERE fingerprint = ?",
                [$row['fingerprint']]);
            try {
                $caller = $this->authorized($row['context_id']);
                $alert = $this->intervention($caller, $row['announced']);
                $items = $alert && $alert['intervention'] !== $row['last_intervention'] ? []
                    : (new WebInbox($this->db))->pending($caller, alertsOnly: true)['items'];
            } catch (Fault $error) {
                if ($error->status !== 403) {
                    throw $error;
                }
                return null;
            }
            // A new incident goes first. Regular messages follow on the next check of this row.
            $column = 'last_delivery';
            $last = end($items);
            $sent = $last ? $last['id'] : null;
            if ($alert && $alert['intervention'] !== $row['last_intervention']) {
                $column = 'last_intervention';
                $sent = $alert['intervention'];
            }
            if (!$sent || $sent === $row[$column]) {
                return null;
            }
            if ($alert) {
                $this->db->run("UPDATE web_push SET last_intervention = ?, waking_for_intervention = true,
                    announced = array_append(ARRAY(SELECT intervention FROM session_activity
                        WHERE intervention = ANY(web_push.announced)), ?::uuid) WHERE fingerprint = ?",
                    [$sent, $sent, $row['fingerprint']]);
            } else {
                $this->db->run("UPDATE web_push SET last_delivery = ?, waking_for_intervention = false
                    WHERE fingerprint = ?", [$sent, $row['fingerprint']]);
            }
            return $row + ['sent' => $sent, 'column' => $column];
        });
        if (!$job) {
            return false;
        }
        $raw = base64_decode($job['sealed_endpoint'], true);
        $endpoint = sodium_crypto_secretbox_open(substr($raw, 24), substr($raw, 0, 24), $this->secret);
        if (!$endpoint || !hash_equals(hash('sha256', $endpoint), $job['fingerprint'])) {
            return false;
        }
        $status = ($transport ?? $this->sender->send(...))($endpoint);
        $column = $job['column'];
        $where = " WHERE fingerprint = ? AND context_id = ? AND $column = ?";
        $args = [$job['fingerprint'], $job['context_id'], $job['sent']];
        if (in_array($status, [404, 410], true)) {
            $this->db->run('DELETE FROM web_push'.$where, $args);
        } elseif ($status < 200 || $status >= 300) {
            $this->db->run("UPDATE web_push SET $column = ?, announced = ?::uuid[], waking_for_intervention = ?::boolean, next_check = now() + interval '1 minute'".$where,
                [$job[$column], $job['announced'], (int)$job['waking_for_intervention'], ...$args]);
        }
        return true;
    }
}
