<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use Sowapps\SoHub\Application\Context;
use Sowapps\SoHub\Application\LiveSubscriptions;
use Sowapps\SoHub\Protocol\Operation;

/**
 * Optional Mercure relay: private change signals only, never message content.
 * Environment (all optional; without them realtime is off and clients keep polling):
 *   SOHUB_MERCURE_URL         internal hub endpoint used to publish (loopback / private network)
 *   SOHUB_MERCURE_PUBLIC_URL  canonical public hub URL, equal to the hub resource identifier and token audience
 *   SOHUB_MERCURE_ISSUER      token issuer, defaults to the origin of the public URL
 *   MERCURE_PUBLISHER_JWT_KEY / MERCURE_SUBSCRIBER_JWT_KEY  HS256 secrets shared with the hub
 */
final readonly class Realtime
{
    public const CHANNEL = 'sohub_change';
    private const DETAIL = 'https://mercure.rocks/authorization-detail';
    private const SUBSCRIBER_LIFETIME = 60;
    private const PUBLISHER_LIFETIME = 60;
    private const ID = '/\A[A-Za-z0-9_-]{1,64}\z/';

    public function __construct(
        private string $internalUrl,
        private string $publicUrl,
        private string $issuer,
        private string $publisherKey,
        private string $subscriberKey,
    ) {
        foreach ([$internalUrl ?: $publicUrl, $publicUrl, $issuer] as $url) {
            if (!preg_match('#\Ahttps?://[^\s/?\#]+#', $url)) {
                throw new \InvalidArgumentException('Invalid realtime URL.');
            }
        }
        if (($publisherKey !== '' && strlen($publisherKey) < 32) || ($subscriberKey !== '' && strlen($subscriberKey) < 32)) {
            throw new \InvalidArgumentException('Realtime keys are too short.');
        }
    }

    public static function configured(): ?self
    {
        $internal = (string) getenv('SOHUB_MERCURE_URL');
        $public = rtrim((string) getenv('SOHUB_MERCURE_PUBLIC_URL'), '/');
        $publisher = (string) getenv('MERCURE_PUBLISHER_JWT_KEY');
        $subscriber = (string) getenv('MERCURE_SUBSCRIBER_JWT_KEY');
        if ($public === '' || (($internal === '' || $publisher === '') && $subscriber === '')) {
            return null;
        }
        $issuer = (string) getenv('SOHUB_MERCURE_ISSUER');
        if ($issuer === '') {
            $parts = parse_url($public);
            $issuer = ($parts['scheme'] ?? '').'://'.($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '');
        }
        return new self($internal, $public, rtrim($issuer, '/'), $publisher, $subscriber);
    }

    /** Private per-device topic: exact organization and source point, opaque to clients. */
    public static function topic(string $organization, string $point): string
    {
        return 'urn:sohub:live:'.$organization.':'.$point;
    }

    /** Read the optional relay configuration only after the browser view has been checked. */
    public static function subscriptions(): LiveSubscriptions
    {
        return new class implements LiveSubscriptions {
            public function grant(Context $caller): ?array
            {
                return Realtime::subscription($caller);
            }
        };
    }

    /** Subscription grant for /app/live, only for the caller's own source point. */
    public static function subscription(Context $caller): ?array
    {
        $live = self::configured();
        if (!$live || $live->subscriberKey === '' || $caller->source === null || !in_array(Operation::Inbox, $caller->operations, true)
            || !preg_match(self::ID, $caller->organization) || !preg_match(self::ID, $caller->source)) {
            return null;
        }
        $topic = self::topic($caller->organization, $caller->source);
        $expires = time() + self::SUBSCRIBER_LIFETIME;
        return [
            'token' => $live->token($live->subscriberKey, 'subscribe', $topic, $caller->id, $expires),
            'topic' => $topic,
            'expires' => $expires,
            'url' => $live->publicUrl,
        ];
    }

    /** Publish one signal for a decoded notification payload; false when dropped or failed. */
    public function relay(string $payload, ?callable $post = null): bool
    {
        $change = json_decode($payload, true);
        if ($this->publisherKey === '' || $this->internalUrl === '' || !is_array($change) || !is_string($change['o'] ?? null) || !is_string($change['p'] ?? null)
            || !preg_match(self::ID, $change['o']) || !preg_match(self::ID, $change['p'])) {
            return false;
        }
        $topic = self::topic($change['o'], $change['p']);
        $token = $this->token($this->publisherKey, 'publish', $topic, 'sohub', time() + self::PUBLISHER_LIFETIME);
        $body = http_build_query(['topic' => $topic, 'private' => 'true', 'data' => '{"changed":true}']);
        return ($post ?? $this->post(...))($this->internalUrl, $token, $body);
    }

    /**
     * Listen for committed changes for a bounded time, then return; the supervisor restarts the process.
     * Failed publishes are dropped: clients keep polling.
     */
    public function listen(\Pdo\Pgsql $pdo, int $seconds, ?callable $post = null): int
    {
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('LISTEN '.self::CHANNEL);
        $stop = hrtime(true) + $seconds * 1_000_000_000;
        $probe = time() + 30;
        $sent = 0;
        while (hrtime(true) < $stop) {
            $first = $pdo->getNotify(PDO::FETCH_ASSOC, 1000);
            if (time() >= $probe) {
                $pdo->query('SELECT 1');
                $probe = time() + 30;
            }
            if (!$first) {
                continue;
            }
            // Coalesce a short burst into one signal per device.
            $batch = [$first['payload'] => true];
            for ($i = 0; $i < 200 && ($next = $pdo->getNotify(PDO::FETCH_ASSOC, 10)); $i++) {
                $batch[$next['payload']] = true;
            }
            foreach (array_keys($batch) as $payload) {
                $sent += $this->relay((string) $payload, $post) ? 1 : 0;
            }
        }
        return $sent;
    }

    private function post(string $url, string $token, string $body): bool
    {
        $context = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => "Authorization: Bearer $token\r\nContent-Type: application/x-www-form-urlencoded\r\n",
            'content' => $body,
            'timeout' => 2.0,
            'ignore_errors' => true,
            'follow_location' => 0,
        ]]);
        $result = @file_get_contents($url, false, $context);
        $headers = http_get_last_response_headers();
        $status = isset($headers[0]) && preg_match('#\AHTTP/\S+ (\d{3})#', $headers[0], $m) ? (int) $m[1] : 0;
        return $result !== false && $status >= 200 && $status < 300;
    }

    private function token(string $key, string $action, string $topic, string $subject, int $expires): string
    {
        $now = time();
        $segments = [
            ['alg' => 'HS256', 'typ' => 'at+jwt'],
            [
                'iss' => $this->issuer,
                'sub' => $subject,
                'aud' => $this->publicUrl,
                'iat' => $now,
                'exp' => $expires,
                'authorization_details' => [[
                    'type' => self::DETAIL,
                    'actions' => [$action],
                    'topics' => [['match' => $topic, 'match_type' => 'exact']],
                ]],
            ],
        ];
        $input = implode('.', array_map(static fn (array $part) => self::encode(
            json_encode($part, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)), $segments));
        return $input.'.'.self::encode(hash_hmac('sha256', $input, $key, true));
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
