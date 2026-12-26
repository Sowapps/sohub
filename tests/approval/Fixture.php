<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\ApprovalFixture;

require_once __DIR__.'/../../scripts/approval/Verifier.php';

final readonly class Fixture
{
    private string $pc;
    private string $phone;
    public Pins $pins;
    public array $fields;
    public string $envelope;
    public LocalContext $context;

    public function __construct()
    {
        $this->pc = sodium_crypto_sign_keypair();
        $this->phone = sodium_crypto_sign_keypair();
        $this->pins = new Pins(
            'pc-test', sodium_crypto_sign_publickey($this->pc), random_bytes(32),
            sodium_crypto_sign_publickey($this->phone), 'example.invalid',
            'android:apk-key-hash:'.sodium_bin2base64(random_bytes(32), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING),
        );
        $this->context = new LocalContext(1010, 10, true, 'fixture.observe', 'sample=123');
        $this->fields = [
            'version' => 1, 'pc' => $this->pins->pcId, 'credential' => bin2hex($this->pins->credentialId),
            'id' => bin2hex(random_bytes(16)), 'nonce' => bin2hex(random_bytes(16)),
            'created' => 1000, 'expires' => 1300, 'lifetime' => 300,
            'action' => $this->context->enabledAction, 'inputs' => hash('sha256', $this->context->inputs),
            'description' => 'Observe a test value', 'scope' => 'Offline fixture', 'effects' => 'None',
        ];
        $this->envelope = $this->sign(json_encode($this->fields, JSON_THROW_ON_ERROR));
    }

    public function sign(string $bytes): string
    {
        return sodium_crypto_sign_detached(Plan::DOMAIN.$bytes, sodium_crypto_sign_secretkey($this->pc)).$bytes;
    }

    public function assertion(string $envelope, array $client = [], int $flags = 5, ?string $rp = null): ?array
    {
        $verified = Plan::open($this->pins, $envelope);
        if (!$verified) {
            return null;
        }
        // Build a test vector independently, including the original PC signature in the challenge.
        $challenge = hash('sha256', "sohub/fixture/assertion/v1\0".$envelope, true);
        $json = json_encode(array_replace([
            'type' => 'webauthn.get', 'challenge' => rtrim(strtr(base64_encode($challenge), '+/', '-_'), '='),
            'origin' => $this->pins->origin, 'crossOrigin' => false,
        ], $client), JSON_THROW_ON_ERROR);
        $auth = hash('sha256', $rp ?? $this->pins->rpId, true).pack('CN', $flags, 0);
        return [
            'planId' => $verified->fields['id'], 'credentialId' => $this->pins->credentialId,
            'clientDataJSON' => $json, 'authenticatorData' => $auth,
            'signature' => sodium_crypto_sign_detached(
                $auth.hash('sha256', $json, true), sodium_crypto_sign_secretkey($this->phone)
            ),
        ];
    }
}

final class MemorySlot implements Pending
{
    private ?string $digest;

    public function __construct(string $envelope, private readonly LocalContext $context)
    {
        $this->digest = hash('sha256', $envelope);
    }

    public function consume(string $digest, callable $eligible): bool
    {
        if ($digest !== $this->digest) {
            return false;
        }
        $this->digest = null;
        return $eligible($this->context);
    }
}
