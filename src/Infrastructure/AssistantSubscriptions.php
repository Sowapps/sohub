<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use Sowapps\SoHub\Application\{AssistantEvents, AssistantNotification, Context};
use Sowapps\SoHub\Protocol\{Fault, Operation};

final readonly class AssistantSubscriptions implements AssistantEvents
{
    // Both queue selection and dispatch use the current incoming messages of subscription s.
    public const string PERSONAL_EVENTS = <<<'SQL'
        SELECT m.id AS message_id, m.created_at, d.id AS delivery_id
        FROM message m JOIN delivery d ON d.message_id=m.id
        WHERE s.stream='personal' AND m.target_id=ch.contact_id AND m.source_id=r.phone_id
            AND m.created_at>=s.starts_at AND d.state='recorded' AND NOT m.silent AND m.expires_at>now()
        SQL;

    // The expiration of a peer request limits retries of the write only.
    public const string PEER_EVENTS = <<<'SQL'
        SELECT n.id, n.created_at, n.dialogue_id
        FROM active_assistant_dialogue p JOIN agent_dialogue_message n
            ON n.dialogue_id=p.dialogue_id AND n.source_id=p.peer_id
        WHERE p.consent_id=s.consent_id AND s.stream='peer'
            AND n.created_at>=s.starts_at AND n.requested_at IS NULL
        SQL;

    public AssistantWakeSettings $settings;

    public function __construct(private Database $db, private AssistantNotification $sender,
        #[\SensitiveParameter] private string $key, ?AssistantWakeSettings $settings = null)
    {
        $this->settings = $settings ?? AssistantWakeSettings::load();
    }

    public static function configured(Database $db): ?self
    {
        $origin = (string) getenv('SOHUB_EVENT_CALLBACK_ORIGIN');
        $domains = (string) getenv('SOHUB_EVENT_CALLBACK_DOMAINS');
        $master = base64_decode((string) getenv('SOHUB_PUSH_KEY'), true);
        if (($origin==='' && $domains==='') || !$master || strlen($master)!==32) return null;
        try {
            $settings = AssistantWakeSettings::load();
            $callback = new AssistantCallback($origin,$domains,$settings);
        } catch (\InvalidArgumentException) {
            // A disabled event destination must not interrupt inbox delivery.
            return null;
        }
        return new self($db, new AssistantNotification($callback),
            sodium_crypto_generichash('sohub/assistant-events/v1',$master),$settings);
    }

    public function streams(Context $caller): array
    {
        return $this->available($caller,null);
    }

    public function accepts(Context $caller, string $stream, array $job): bool
    {
        $dialogue = null;
        if ($stream==='peer') {
            $dialogue = $this->db->run('SELECT event.dialogue_id FROM assistant_subscription s
                JOIN LATERAL ('.self::PEER_EVENTS.') event ON event.id=?
                WHERE s.id=? AND s.consent_id=? AND s.sealed=? AND s.expires_at>clock_timestamp()',
                [$job['message_id'],$job['id'],$caller->delegation,$job['sealed']])->fetchColumn();
            if (!$dialogue) return false;
        }
        return in_array($stream,$this->available($caller,$dialogue),true);
    }

    private function available(Context $caller, ?string $dialogue): array
    {
        if ($caller->channel!=='assistant' || !$caller->source || !in_array(Operation::Inbox,$caller->operations,true)
            || !in_array(Operation::Receive,$caller->operations,true)) return [];
        $channels = $this->db->run('SELECT p.dialogue_id FROM assistant_channel ch
            JOIN app_grant g ON g.consent_id=ch.consent_id AND g.revoked_at IS NULL
            LEFT JOIN active_assistant_dialogue p ON p.consent_id=ch.consent_id
            WHERE ch.consent_id=? AND ch.contact_id=? AND ch.events_allowed', [$caller->delegation,$caller->source])
            ->fetchAll(PDO::FETCH_COLUMN);
        if (!$channels) return [];
        $streams = ['personal'];
        if ($channels[0] && in_array(Operation::Peers,$caller->operations,true)) {
            $peers = new AgentDialogues($this->db, new CurrentAccess($this->db));
            $live = array_column($peers->peers($caller,(object)[])['items'],'id');
            $allowed = array_intersect($channels,$live);
            if ($dialogue===null ? $allowed : in_array($dialogue,$allowed,true)) $streams[] = 'peer';
        }
        return $streams;
    }

    private function id(Context $caller, string $stream, #[\SensitiveParameter] string $url): string
    {
        return 'sub_'.hash('sha256',json_encode([$caller->id,AssistantNotification::NAME,$stream,$url],JSON_THROW_ON_ERROR));
    }

    private function seal(string $id, #[\SensitiveParameter] array $destination): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return base64_encode($nonce.sodium_crypto_secretbox(json_encode($destination,JSON_THROW_ON_ERROR),
            $nonce,sodium_crypto_generichash($id,$this->key)));
    }

    private function open(string $id, string $sealed): array
    {
        $raw = base64_decode($sealed,true);
        if (!$raw || strlen($raw)<40) throw Fault::denied();
        $clear = sodium_crypto_secretbox_open(substr($raw,24),substr($raw,0,24),sodium_crypto_generichash($id,$this->key));
        return $clear ? json_decode($clear,true,flags:JSON_THROW_ON_ERROR) : throw Fault::denied();
    }

    public function subscribe(Context $caller, string $stream, #[\SensitiveParameter] string $url,
        #[\SensitiveParameter] string $secret, ?int $seconds): array
    {
        if (!in_array($stream,$this->streams($caller),true)) throw Fault::denied();
        $id = $this->id($caller,$stream,$url);
        $limit = $this->settings->subscriptionSeconds;
        $seconds = min($seconds ?? $limit, $limit);
        $destination = ['url'=>$url,'key'=>base64_encode($secret)];
        $old = $this->db->run("SELECT sealed, verified_at, verified_at > now()-make_interval(secs=>?) AS fresh
            FROM assistant_subscription WHERE id=? AND expires_at>now()", [$this->settings->verificationSeconds,$id])->fetch(PDO::FETCH_ASSOC);
        $previous = $old ? $this->open($id,$old['sealed']) : null;
        $same = $previous && hash_equals($previous['key'],$destination['key']);
        $cached = $same && $old['fresh'];
        if (!$cached && !$this->sender->verify($id,$destination)) return [];
        if ($same && ($previous['rotate_until'] ?? 0)>time()) $destination = $previous;
        if ($previous && !$same) $destination += ['previous'=>$previous['key'],'rotate_until'=>time()+$this->settings->rotationSeconds];
        $sealed = $this->seal($id,$destination);
        $verified = $cached ? $old['verified_at'] : null;
        return $this->db->transaction(function () use ($caller,$stream,$id,$sealed,$verified,$seconds) {
            $current = (new CurrentAccess($this->db))->current($caller->id);
            $this->db->run('SELECT 1 FROM assistant_channel WHERE consent_id=? FOR UPDATE',[$current->delegation]);
            if (!in_array($stream,$this->streams($current),true)) throw Fault::denied();
            // A changed endpoint must never inherit earlier events. Resuming the
            // identical subscription preserves its starts_at and deduplication log.
            $this->db->run('DELETE FROM assistant_subscription
                WHERE consent_id=? AND stream=? AND expires_at<=now() AND id<>?',
                [$current->delegation,$stream,$id]);
            $expiry = $this->db->run(<<<'SQL'
                INSERT INTO assistant_subscription (id,consent_id,stream,sealed,verified_at,expires_at)
                SELECT ?,?, ?,?,coalesce(?::timestamptz,now()),least(expires_at,now()+make_interval(secs=>?))
                FROM access_context WHERE id=?
                ON CONFLICT (consent_id,stream) DO UPDATE SET sealed=excluded.sealed,
                    verified_at=excluded.verified_at, expires_at=excluded.expires_at
                WHERE assistant_subscription.id=excluded.id
                RETURNING to_char(expires_at,'YYYY-MM-DD"T"HH24:MI:SS"Z"')
                SQL, [$id,$current->delegation,$stream,$sealed,$verified,$seconds,$current->id])->fetchColumn();
            if (!$expiry) throw Fault::denied();
            return ['id'=>$id,'refreshBefore'=>$expiry,'cursor'=>null,'truncated'=>false];
        });
    }

    public function send(array $job): int
    {
        // unavailable_session applies the grant's lifetime, including the distinction
        // between a sleeping browser and a withdrawn account or device.
        $stream = $this->db->run('SELECT s.stream FROM assistant_subscription s
            JOIN assistant_consent a ON a.id=s.consent_id JOIN access_context c ON c.id=a.context_id
            JOIN assistant_channel ch ON ch.consent_id=s.consent_id AND ch.contact_id=c.source_id AND ch.events_allowed
            JOIN app_grant g ON g.consent_id=s.consent_id AND g.revoked_at IS NULL
            WHERE s.id=? AND s.sealed=? AND s.expires_at>clock_timestamp() AND c.id=?
            AND NOT EXISTS (SELECT FROM unavailable_session WHERE contact_id=c.source_id)',
            [$job['id'],$job['sealed'],$job['context']])->fetchColumn();
        if (!$stream) return 0;
        try {
            if (!$this->db->transaction(function () use ($stream,$job) {
                $caller = (new CurrentAccess($this->db))->current($job['context']);
                if (!$this->accepts($caller,$stream,$job)) return false;
                if ($stream==='peer') return true;
                // A phone receipt or a changed destination may have won the race
                // between reserving a callback and starting the HTTP request.
                $delivery = $this->db->run('SELECT event.delivery_id FROM assistant_subscription s
                    JOIN assistant_channel ch ON ch.consent_id=s.consent_id
                    JOIN assistant_registration r ON r.client_id=ch.client_id
                    JOIN LATERAL ('.self::PERSONAL_EVENTS.') event ON true
                    WHERE s.id=? AND s.consent_id=? AND s.sealed=? AND s.expires_at>clock_timestamp()
                        AND event.message_id=?',
                    [$job['id'],$caller->delegation,$job['sealed'],$job['message_id']])->fetchColumn();
                return $delivery && (new WebInbox($this->db))->pending($caller,delivery:$delivery)['items'];
            })) return 0;
        } catch (Fault $error) {
            if (!in_array($error->status,[403,404],true)) throw $error;
            return 0;
        }
        return $this->sender->deliver($job['id'],$this->open($job['id'],$job['sealed']),
            $job['message_id'],$job['occurred']);
    }

    public function unsubscribe(Context $caller, string $stream, #[\SensitiveParameter] string $url): void
    {
        $this->db->run('DELETE FROM assistant_subscription WHERE consent_id=? AND id=?',
            [$caller->delegation,$this->id($caller,$stream,$url)]);
    }
}
