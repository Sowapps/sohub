<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use Sowapps\SoHub\Application\Context;
use Sowapps\SoHub\Protocol\Fault;
use Sowapps\SoHub\Protocol\Operation;

final readonly class WebPush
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
                    sealed_endpoint = excluded.sealed_endpoint, last_delivery = NULL', [$id, $context, $sealed]);
            } elseif ($action === 'disable') {
                $this->db->run('DELETE FROM web_push WHERE fingerprint = ? AND context_id = ?', $params);
            } elseif ($action === 'wake') {
                $delivery = $this->db->run('SELECT last_delivery FROM web_push
                    WHERE fingerprint = ? AND context_id = ? FOR SHARE', $params)->fetchColumn();
                if ($delivery && $item = (new WebInbox($this->db))->pending($caller, delivery: $delivery, alertsOnly: true)['items'][0] ?? null) {
                    return ['view' => $context, 'contact' => $item['contact_point_id']];
                }
            } else {
                throw Fault::invalid();
            }
            return [];
        });
    }

    public function tick(?callable $transport = null): bool
    {
        $job = $this->db->transaction(function () {
            $row = $this->db->run("SELECT w.* FROM web_push w JOIN access_context c ON c.id = w.context_id
                WHERE w.next_check <= clock_timestamp() AND c.revoked_at IS NULL AND c.expires_at > clock_timestamp()
                AND EXISTS (SELECT 1 FROM message m JOIN delivery d ON d.message_id = m.id
                    JOIN delivery_work q ON q.delivery_id = d.id WHERE m.target_id = c.source_id AND NOT m.silent)
                ORDER BY next_check LIMIT 1 FOR UPDATE OF w SKIP LOCKED")->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return null;
            }
            $this->db->run("UPDATE web_push SET next_check = now() + interval '10 seconds' WHERE fingerprint = ?",
                [$row['fingerprint']]);
            try {
                $caller = $this->authorized($row['context_id']);
                $items = (new WebInbox($this->db))->pending($caller, alertsOnly: true)['items'];
            } catch (Fault $error) {
                if ($error->status !== 403) {
                    throw $error;
                }
                return null;
            }
            $last = end($items);
            if (!$last || $last['id'] === $row['last_delivery']) {
                return null;
            }
            $this->db->run('UPDATE web_push SET last_delivery = ? WHERE fingerprint = ?', [$last['id'], $row['fingerprint']]);
            return $row + ['sent' => $last['id']];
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
        $where = ' WHERE fingerprint = ? AND context_id = ? AND last_delivery = ?';
        $args = [$job['fingerprint'], $job['context_id'], $job['sent']];
        if (in_array($status, [404, 410], true)) {
            $this->db->run('DELETE FROM web_push'.$where, $args);
        } elseif ($status < 200 || $status >= 300) {
            $this->db->run("UPDATE web_push SET last_delivery = ?, next_check = now() + interval '1 minute'".$where,
                [$job['last_delivery'], ...$args]);
        }
        return true;
    }
}
