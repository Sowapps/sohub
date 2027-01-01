<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use Sowapps\SoHub\Application\Context;
use Sowapps\SoHub\Application\PushNotices;
use Sowapps\SoHub\Application\PushRecovery;
use Sowapps\SoHub\Application\PushSubscriptions;
use Sowapps\SoHub\Protocol\Fault;
use Sowapps\SoHub\Protocol\Operation;

final readonly class WebPush implements PushSubscriptions, PushRecovery, PushNotices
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

    // Sharing the eligibility predicate also prevents stale offers from taking
    // another subscription's wake slot. Hints without an offer retain legacy behavior.
    private const string PENDING = <<<'SQL'
        a.state = 'permission' AND a.intervention IS NOT NULL
        AND a.observed_at >= statement_timestamp() - interval '15 seconds'
        AND (NOT a.permission_offer OR EXISTS (
            SELECT 1 FROM terminal_permission p
            JOIN terminal_cancel t ON t.contact_id=p.contact_id AND t.generation=p.generation
            WHERE p.contact_id=a.contact_id AND t.instance_id=a.instance_id AND p.driver_id=a.intervention
                AND t.announced_at>statement_timestamp()-interval '10 seconds'
                AND (t.state IS NULL OR t.state NOT IN ('pending','claimed','resume_pending','resume_claimed','compact_pending','compact_claimed')
                    OR t.deadline<=statement_timestamp())
                AND p.state='open' AND p.deadline>statement_timestamp()))
        SQL;

    // An opaque, view-specific equality check. Never expose the driver's identifier.
    private function notice(Context $caller, array $alert): string
    {
        return hash_hmac('sha256', $caller->id.'/'.$alert['contact'].'/'.$alert['intervention'], $this->secret);
    }

    // A fresh permission incident of one exact, current, open session this caller
    // owns and is authorized to see. Anything else, including a cleared state, is no alert.
    private function intervention(Context $caller, string $skip = '{}', ?string $only = null, ?string $contact = null): ?array
    {
        if (!$caller->source || $caller->represented || $caller->delegation
            || !in_array($caller->channel, ['web', 'phone'], true)) {
            return null;
        }
        $pending = self::PENDING;
        return $this->db->run('WITH owned AS ('.SessionWindow::OWNED.') '.<<<SQL
            SELECT o.contact, o.name, a.intervention, a.permission_offer FROM owned o
            JOIN allowed_contact g ON g.contact_id = o.contact
            JOIN session_activity a ON a.contact_id = o.contact AND a.instance_id = o.instance_id
            WHERE g.context_id = ? AND o.organization_id = ? AND o.actor_id = ? AND o.source_id = ?
                AND o.closed IS NULL AND ($pending)
                AND a.intervention <> ALL(?::uuid[]) AND a.intervention = coalesce(?::uuid, a.intervention)
                AND o.contact = coalesce(?::uuid, o.contact)
            ORDER BY a.observed_at DESC, a.intervention LIMIT 1
            SQL, [$caller->id, $caller->organization, $caller->actor, $caller->source, $skip, $only, $contact])->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function current(string $context, string $endpoint, array $notices): array
    {
        if (!PushSender::origin($endpoint)) throw Fault::invalid();
        return $this->db->transaction(function () use ($context, $endpoint, $notices) {
            $caller = $this->authorized($context);
            if (!$this->db->run('SELECT 1 FROM web_push WHERE fingerprint = ? AND context_id = ?',
                [hash('sha256', $endpoint), $context])->fetchColumn()) return array_fill(0, count($notices), false);
            $inbox = new WebInbox($this->db);
            $current = [];
            foreach ($notices as $notice) {
                ['contact'=>$contact, 'kind'=>$kind] = $notice;
                if ($kind === 'permission') {
                    $alert = $this->intervention($caller, contact:$contact);
                    $current[] = $alert !== null && (!isset($notice['notice'])
                        || hash_equals($this->notice($caller, $alert), $notice['notice']));
                    continue;
                }
                $item = $inbox->pending($caller, peer:$contact, alertsOnly:true,
                    newest:true, questionsOnly:$kind==='reply', displayed:true)['items'][0] ?? null;
                $current[] = $item && ($item['reply'] ? 'reply' : ($item['phase'] ?? 'message')) === $kind;
            }
            return $current;
        });
    }

    private function seal(string $endpoint): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return base64_encode($nonce.sodium_crypto_secretbox($endpoint, $nonce, $this->secret));
    }

    private function gone(array $job): void
    {
        // The provider may answer after an opt-out, a replacement or a fresh enable. Only the
        // exact registration that was attempted can become a non-sending proof of prior consent.
        $this->db->run(<<<'SQL'
            WITH retired AS (
                DELETE FROM web_push WHERE fingerprint = ? AND context_id = ? AND sealed_endpoint = ?
                RETURNING fingerprint, context_id
            )
            INSERT INTO push_replacement (fingerprint,context_id,expires_at)
                SELECT fingerprint,context_id,clock_timestamp() + interval '24 hours' FROM retired
            ON CONFLICT (fingerprint) DO UPDATE SET context_id=excluded.context_id, expires_at=excluded.expires_at
            SQL, [$job['fingerprint'], $job['context_id'], $job['sealed_endpoint']]);
    }

    public function recover(string $context, string $endpoint, string $previous = ''): array
    {
        return $this->db->transaction(function () use ($context, $endpoint, $previous) {
            $this->authorized($context);
            $digest = preg_match('/^sha256:([a-f0-9]{64})$/D', $previous, $match);
            if (!PushSender::origin($endpoint) || ($previous !== '' && !$digest && !PushSender::origin($previous))) {
                throw Fault::invalid();
            }
            $id = hash('sha256', $endpoint);
            $from = $previous === '' ? $id : ($digest ? $match[1] : hash('sha256', $previous));
            $rows = $this->db->run('SELECT w.fingerprint, w.context_id, (o.actor_id = c.actor_id
                    AND o.organization_id = c.organization_id
                    AND o.represented_id IS NOT DISTINCT FROM c.represented_id
                    AND EXISTS (SELECT 1 FROM contact_point p WHERE p.id=o.source_id AND p.ended_at IS NULL)) AS same
                FROM web_push w JOIN access_context o ON o.id = w.context_id JOIN access_context c ON c.id = ?
                WHERE w.fingerprint IN (?, ?) ORDER BY w.fingerprint FOR UPDATE OF w',
                [$context, $id, $from])->fetchAll(PDO::FETCH_ASSOC);
            if (in_array(false, array_column($rows, 'same'), true)) {
                return ['enabled' => false];
            }
            $held = array_column($rows, 'context_id', 'fingerprint');
            // An expired login can be replaced. A withdrawn device or a different identity cannot.
            $proofs = $this->db->run('SELECT r.fingerprint, (o.actor_id = c.actor_id
                    AND o.organization_id = c.organization_id
                    AND o.represented_id IS NOT DISTINCT FROM c.represented_id
                    AND EXISTS (SELECT 1 FROM contact_point p WHERE p.id=o.source_id AND p.ended_at IS NULL)) AS same
                FROM push_replacement r JOIN access_context o ON o.id = r.context_id JOIN access_context c ON c.id = ?
                WHERE r.fingerprint IN (?, ?) AND r.expires_at > clock_timestamp()
                ORDER BY r.fingerprint FOR UPDATE OF r', [$context, $id, $from])->fetchAll(PDO::FETCH_KEY_PAIR);
            if (in_array(false, $proofs, true)) return ['enabled'=>false];
            if (isset($proofs[$id])) {
                return $from === $id ? ['enabled'=>false, 'replaceable'=>true] : ['enabled'=>false];
            }
            if (isset($proofs[$from])) {
                if (!isset($held[$id])) {
                    if (!$this->db->run('INSERT INTO web_push (fingerprint,context_id,sealed_endpoint)
                        VALUES (?,?,?) ON CONFLICT DO NOTHING', [$id,$context,$this->seal($endpoint)])->rowCount()) {
                        return ['enabled'=>false];
                    }
                    $held[$id] = $context;
                }
                $this->db->run('DELETE FROM push_replacement WHERE fingerprint = ?', [$from]);
            }
            if (!$held) return ['enabled'=>false];
            if ($from !== $id && isset($held[$from])) {
                if (!isset($held[$id])) {
                    $this->db->run('UPDATE web_push SET fingerprint = ?, sealed_endpoint = ? WHERE fingerprint = ?',
                        [$id, $this->seal($endpoint), $from]);
                    $held[$id] = $held[$from];
                } else {
                    $this->db->run('DELETE FROM web_push WHERE fingerprint = ?', [$from]);
                }
            }
            // What was already announced stays announced: a new sign-in repeats nothing.
            if ($held[$id] !== $context) {
                $this->db->run('UPDATE web_push SET context_id = ?, foreground_until = NULL WHERE fingerprint = ?', [$context, $id]);
            }
            return ['enabled' => true];
        });
    }

    // The provider sends an empty signal. A later tick can already have issued another one.
    // Keep references only, independently of the cursors used to suppress repeat sends.
    private static function queue(string $pending, string $kind, string $id): string
    {
        $entries = json_decode($pending,true,flags:JSON_THROW_ON_ERROR);
        // The sender has a 60-second TTL and checks a subscription every ten seconds.
        // Reserve room per kind so a run of ordinary messages cannot displace an intervention.
        $same = array_keys($entries, $kind, true);
        sort($same, SORT_STRING);
        if (count($same) >= 8) unset($entries[$same[0]]);
        $entries[$id] = $kind;
        return json_encode((object) $entries, JSON_THROW_ON_ERROR);
    }

    public function wake(string $context, string $endpoint, string $requestId): array
    {
        if (!PushSender::origin($endpoint)
            || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $requestId)) {
            throw Fault::invalid();
        }
        return $this->db->transaction(fn () =>
            $this->readWake($this->authorized($context), hash('sha256', $endpoint), $requestId));
    }

    // Both a first read and a retry must still prove the active grant, sender and exact target.
    private function resolveWake(Context $caller, string $kind, ?string $id): array
    {
        if ($kind === 'quota') return ['view'=>$caller->id, 'quota'=>true];
        if (!$id) return [];
        if ($kind === 'permission') {
            $alert = $this->intervention($caller, only:$id);
            if (!$alert) return [];
            $result = ['view'=>$caller->id, 'contact'=>$alert['contact'], 'name'=>$alert['name'], 'intervention'=>true];
            if ($alert['permission_offer']) $result['notice'] = $this->notice($caller, $alert);
            return $result;
        }
        $item = (new WebInbox($this->db))->pending($caller, delivery:$id, alertsOnly:true)['items'][0] ?? null;
        // A queued request must never become an ordinary message in flight.
        if (!$item || ($kind === 'reply') !== $item['reply']) return [];
        return ['view'=>$caller->id, 'contact'=>$item['contact_point_id'], 'name'=>$item['name']]
            + ($item['reply'] ? ['reply'=>true] : [])
            + (isset($item['phase']) ? ['phase'=>$item['phase']] : []);
    }

    private function readWake(Context $caller, string $fingerprint, ?string $requestId = null): array
    {
        $params = [$fingerprint, $caller->id];
        $state = $this->db->run('SELECT pending_wakes, quota_wake, sealed_endpoint FROM web_push
            WHERE fingerprint = ? AND context_id = ? FOR UPDATE', $params)->fetch(PDO::FETCH_ASSOC);
        if (!$state) return [];
        if ($requestId !== null) {
            // Re-enabling or rotating the subscription replaces its random seal. An old request
            // cannot be replayed against that registration, even in the same login.
            $scope = hash('sha256', $caller->id.'/'.$state['sealed_endpoint']);
            if (!$this->db->run('INSERT INTO push_wake_receipt (request_id,subscription_hash)
                VALUES (?,?) ON CONFLICT DO NOTHING', [$requestId,$scope])->rowCount()) {
                $receipt = $this->db->run('SELECT kind,reference_id FROM push_wake_receipt
                    WHERE request_id=? AND subscription_hash=? AND expires_at > clock_timestamp()',
                    [$requestId,$scope])->fetch(PDO::FETCH_ASSOC);
                if (!$receipt) return [];
                return $this->resolveWake($caller, $receipt['kind'], $receipt['reference_id']);
            }
        }
        $entries = json_decode($state['pending_wakes'],true,flags:JSON_THROW_ON_ERROR);
        if (!$entries && !$state['quota_wake']) return [];
        ksort($entries, SORT_STRING);
        $result = [];
        foreach (['permission','reply','quota','message'] as $kind) {
            if ($kind === 'quota' && $state['quota_wake']) {
                $id = null;
                $result = $this->resolveWake($caller, $kind, $id);
                break;
            }
            foreach (array_keys($entries, $kind, true) as $id) {
                unset($entries[$id]);
                $result = $this->resolveWake($caller, $kind, $id);
                if (!$result) continue;
                break 2;
            }
        }
        if ($requestId !== null && $result) {
            $this->db->run('UPDATE push_wake_receipt SET kind=?, reference_id=? WHERE request_id=?',
                [isset($result['reply']) ? 'reply' : $kind, $id, $requestId]);
        }
        $this->db->run('UPDATE web_push SET pending_wakes = ?::jsonb, quota_wake = ?::boolean
            WHERE fingerprint = ? AND context_id = ?', [json_encode((object) $entries, JSON_THROW_ON_ERROR),
                (int)($state['quota_wake'] && !isset($result['quota'])), ...$params]);
        return $result;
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
            if ($action === 'visible' || $action === 'hidden') {
                // Yield ordinary delivery to the active inbox. Never move a
                // receipt cursor or opt a browser in through this heartbeat.
                $until = $action === 'visible' ? "clock_timestamp() + interval '25 seconds'" : 'NULL';
                $changed = $this->db->run("UPDATE web_push SET foreground_until = $until
                    WHERE fingerprint = ? AND context_id = ?", $params);
                return ['enabled'=>$changed->rowCount() === 1];
            }
            if ($action === 'enable') {
                $this->db->run('INSERT INTO web_push (fingerprint, context_id, sealed_endpoint) VALUES (?, ?, ?)
                    ON CONFLICT (fingerprint) DO UPDATE SET context_id = excluded.context_id,
                    sealed_endpoint = excluded.sealed_endpoint, foreground_until = NULL,
                    last_delivery = CASE WHEN web_push.context_id = excluded.context_id THEN web_push.last_delivery END,
                    pending_wakes = CASE WHEN web_push.context_id = excluded.context_id
                        THEN web_push.pending_wakes ELSE excluded.pending_wakes END,
                    quota_wake = web_push.context_id = excluded.context_id AND web_push.quota_wake,
                    waking_for_intervention = web_push.context_id = excluded.context_id AND web_push.waking_for_intervention,
                    announced = CASE WHEN web_push.context_id = excluded.context_id
                        THEN web_push.announced ELSE ARRAY[]::uuid[] END,
                    last_intervention = CASE WHEN web_push.context_id = excluded.context_id
                        THEN web_push.last_intervention END', [$id, $context, $this->seal($endpoint)]);
                $this->db->run('DELETE FROM push_replacement WHERE fingerprint = ?', [$id]);
            } elseif ($action === 'disable') {
                $this->db->run('DELETE FROM web_push WHERE fingerprint = ? AND context_id = ?', $params);
                $this->db->run('DELETE FROM push_replacement r USING access_context o, access_context c
                    WHERE r.fingerprint=? AND c.id=? AND o.id=r.context_id AND o.actor_id=c.actor_id
                        AND o.organization_id=c.organization_id AND o.represented_id IS NOT DISTINCT FROM c.represented_id',
                    $params);
            } elseif ($action === 'wake') {
                return $this->readWake($caller, $id);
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
            RETURNING w.fingerprint, w.context_id, w.sealed_endpoint', [$actor])->fetchAll(PDO::FETCH_ASSOC);
        $sent = 0;
        foreach ($rows as $row) {
            $raw = base64_decode($row['sealed_endpoint'], true);
            $endpoint = sodium_crypto_secretbox_open(substr($raw, 24), substr($raw, 0, 24), $this->secret);
            if ($endpoint && hash_equals(hash('sha256', $endpoint), $row['fingerprint'])) {
                $status = ($transport ?? $this->sender->send(...))($endpoint);
                $sent += (int) ($status >= 200 && $status < 300);
                if (in_array($status, [404, 410], true)) {
                    $this->gone($row);
                } elseif ($status < 200 || $status >= 300) {
                    $this->db->run('UPDATE web_push SET quota_wake = false WHERE fingerprint = ? AND context_id = ?
                        AND sealed_endpoint = ?', [$row['fingerprint'], $row['context_id'], $row['sealed_endpoint']]);
                }
            }
        }
        return $sent;
    }

    public function tick(?callable $transport = null): bool
    {
        $job = $this->db->transaction(function () {
            $eligible = InteractionState::ALERT;
            $pendingOffer = self::PENDING;
            $row = $this->db->run("WITH expired_wakes AS (
                    DELETE FROM push_wake_receipt WHERE expires_at <= statement_timestamp()
                ), expired_proofs AS (
                    DELETE FROM push_replacement WHERE expires_at <= statement_timestamp()
                ) SELECT w.* FROM web_push w JOIN access_context c ON c.id = w.context_id
                WHERE w.next_check <= clock_timestamp() AND c.revoked_at IS NULL AND c.expires_at > clock_timestamp()
                AND ((w.foreground_until IS NULL OR w.foreground_until <= clock_timestamp())
                    AND EXISTS (SELECT 1 FROM message m JOIN delivery d ON d.message_id = m.id
                    JOIN delivery_work q ON q.delivery_id = d.id WHERE m.target_id = c.source_id AND NOT m.silent
                    AND (w.last_delivery IS NULL OR d.id > w.last_delivery)
                    AND m.expires_at > statement_timestamp() AND d.state = 'recorded' AND ($eligible))
                    OR EXISTS (SELECT 1 FROM session_activity a JOIN allowed_contact g ON g.contact_id = a.contact_id
                        WHERE g.context_id = c.id AND ($pendingOffer)
                        AND a.intervention <> ALL(w.announced)))
                ORDER BY next_check LIMIT 1 FOR UPDATE OF w SKIP LOCKED")->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return null;
            }
            $this->db->run("UPDATE web_push SET next_check = now() + interval '10 seconds' WHERE fingerprint = ?",
                [$row['fingerprint']]);
            try {
                $caller = $this->authorized($row['context_id']);
                $alert = $this->intervention($caller, $row['announced']);
                if ($alert && $alert['intervention'] === $row['last_intervention']) $alert = null;
                $item = $alert ? null : (new WebInbox($this->db))->nextAlert($caller, $row['last_delivery']);
            } catch (Fault $error) {
                if ($error->status !== 403) {
                    throw $error;
                }
                return null;
            }
            if (!$alert && !$item) return null;
            $column = $alert ? 'last_intervention' : 'last_delivery';
            $sent = $alert['intervention'] ?? $item['id'];
            $kind = $alert ? 'permission' : ($item['reply'] ? 'reply' : 'message');
            $pending = self::queue($row['pending_wakes'], $kind, $sent);
            if ($alert) {
                $this->db->run("UPDATE web_push SET last_intervention = ?, waking_for_intervention = true,
                    announced = array_append(ARRAY(SELECT intervention FROM session_activity
                        WHERE intervention = ANY(web_push.announced)), ?::uuid),
                    pending_wakes = ?::jsonb WHERE fingerprint = ?",
                    [$sent, $sent, $pending, $row['fingerprint']]);
            } else {
                $this->db->run("UPDATE web_push SET last_delivery = ?, waking_for_intervention = false,
                    pending_wakes = ?::jsonb WHERE fingerprint = ?", [$sent, $pending, $row['fingerprint']]);
            }
            return $row + ['sent' => $sent, 'column' => $column, 'urgent' => $kind !== 'message'];
        });
        if (!$job) {
            return false;
        }
        $raw = base64_decode($job['sealed_endpoint'], true);
        $endpoint = sodium_crypto_secretbox_open(substr($raw, 24), substr($raw, 0, 24), $this->secret);
        if (!$endpoint || !hash_equals(hash('sha256', $endpoint), $job['fingerprint'])) {
            return false;
        }
        $status = ($transport ?? $this->sender->send(...))($endpoint, $job['urgent']);
        $column = $job['column'];
        $where = " WHERE fingerprint = ? AND context_id = ? AND $column = ?";
        $args = [$job['fingerprint'], $job['context_id'], $job['sent']];
        if (in_array($status, [404, 410], true)) {
            $this->gone($job);
        } elseif ($status < 200 || $status >= 300) {
            $this->db->run("UPDATE web_push SET $column = ?, announced = ?::uuid[], waking_for_intervention = ?::boolean,
                    pending_wakes = pending_wakes - ?::text, next_check = now() + interval '1 minute'".$where,
                [$job[$column], $job['announced'], (int)$job['waking_for_intervention'], $job['sent'], ...$args]);
        }
        return true;
    }
}
