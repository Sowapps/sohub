<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\ApprovalFixture;

// Test profile only. No enrollment, transport, handler or application entry point.
final readonly class Pins
{
    public function __construct(
        public string $pcId,
        public string $pcKey,
        public string $credentialId,
        public string $credentialKey,
        public string $rpId,
        public string $origin,
    ) {}
}

final readonly class Plan
{
    public const DOMAIN = "sohub/fixture/plan/v1\0";
    private const FIELDS = [
        'version', 'pc', 'credential', 'id', 'nonce', 'created', 'expires', 'lifetime',
        'action', 'inputs', 'description', 'scope', 'effects',
    ];

    private function __construct(public string $envelope, public array $fields) {}

    public static function open(Pins $pins, string $envelope): ?self
    {
        $size = SODIUM_CRYPTO_SIGN_BYTES;
        if (strlen($envelope) <= $size || strlen($envelope) > 4096) {
            return null;
        }
        $bytes = substr($envelope, $size);
        if (!sodium_crypto_sign_verify_detached(substr($envelope, 0, $size), self::DOMAIN.$bytes, $pins->pcKey)) {
            return null;
        }

        // A single flat encoding also rejects duplicate keys, alternate escapes and extra data.
        $plan = json_decode($bytes, true, 3);
        if (!is_array($plan) || array_keys($plan) !== self::FIELDS || json_encode($plan) !== $bytes) {
            return null;
        }
        foreach (['description', 'scope', 'effects'] as $name) {
            $text = $plan[$name];
            if (!is_string($text) || preg_match('/\S/u', $text) !== 1 || strlen($text) > 512
                || preg_match('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', $text) !== 0) {
                return null;
            }
        }
        foreach (['id' => 32, 'nonce' => 32, 'inputs' => 64] as $name => $length) {
            $value = $plan[$name];
            if (!is_string($value) || strlen($value) !== $length || !preg_match('/^[a-f0-9]+$/D', $value)) {
                return null;
            }
        }
        if ($plan['version'] !== 1 || $plan['pc'] !== $pins->pcId
            || $plan['credential'] !== bin2hex($pins->credentialId) || $plan['action'] !== 'fixture.observe'
            || !is_int($plan['created']) || $plan['created'] < 0 || !is_int($plan['expires'])
            || $plan['lifetime'] !== 300 || $plan['expires'] !== $plan['created'] + $plan['lifetime']) {
            return null;
        }
        return new self($envelope, $plan);
    }

    public function challenge(): string
    {
        $bytes = hash('sha256', "sohub/fixture/assertion/v1\0".$this->envelope, true);
        return sodium_bin2base64($bytes, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    }
}

final readonly class LocalContext
{
    public function __construct(
        public int $now,
        public int $elapsedSeconds,
        public bool $credentialActive,
        public ?string $enabledAction,
        public string $inputs,
    ) {}
}

interface Pending
{
    /** Under exclusive access, check the exact pending envelope and current local context.
     * Permanently retire the matched record before reporting success or local invalidation.
     * @param callable(LocalContext): bool $eligible
     */
    public function consume(string $digest, callable $eligible): bool;
}

final readonly class Verifier
{
    public function __construct(
        private Pins $pins,
        private string $storedEnvelope,
        private Pending $pending,
    ) {}

    public function checkOnce(array $response): bool
    {
        $plan = Plan::open($this->pins, $this->storedEnvelope);
        if (!$plan || count($response) !== 5 || ($response['planId'] ?? null) !== $plan->fields['id']
            || ($response['credentialId'] ?? null) !== $this->pins->credentialId) {
            return false;
        }
        $client = $response['clientDataJSON'] ?? null;
        $auth = $response['authenticatorData'] ?? null;
        $signature = $response['signature'] ?? null;
        // Narrow fixture profile. Only this JSON encoding, UP + UV, no extension or backup flags.
        if (!is_string($client) || $client !== json_encode([
            'type' => 'webauthn.get', 'challenge' => $plan->challenge(),
            'origin' => $this->pins->origin, 'crossOrigin' => false,
        ]) || !is_string($auth) || strlen($auth) !== 37
            || substr($auth, 0, 33) !== hash('sha256', $this->pins->rpId, true)."\x05"
            || !is_string($signature) || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
            || !sodium_crypto_sign_verify_detached(
                $signature, $auth.hash('sha256', $client, true), $this->pins->credentialKey
            )) {
            return false;
        }

        $fields = $plan->fields;
        return $this->pending->consume(hash('sha256', $this->storedEnvelope),
            static fn(LocalContext $context): bool =>
                $context->credentialActive
                && $context->enabledAction === $fields['action']
                && hash('sha256', $context->inputs) === $fields['inputs']
                && $context->now >= $fields['created'] && $context->now < $fields['expires']
                && $context->elapsedSeconds >= 0 && $context->elapsedSeconds < $fields['lifetime']
        );
    }
}
