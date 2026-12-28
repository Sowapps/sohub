<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use InvalidArgumentException;
use OpenSSLAsymmetricKey;
use RuntimeException;

// RFC 8292. The push service receives only a bodyless wakeup.
final readonly class PushSender
{
    private OpenSSLAsymmetricKey $key;
    public string $public;

    public function __construct(string $pem, private string $subject)
    {
        $key = openssl_pkey_get_private($pem);
        $ec = $key ? openssl_pkey_get_details($key)['ec'] ?? [] : [];
        if (($ec['curve_name'] ?? '') !== 'prime256v1' || !str_starts_with($subject, 'mailto:')
            || !filter_var(substr($subject, 7), FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Invalid push configuration.');
        }
        $this->key = $key;
        $this->public = self::encode("\x04".self::pad($ec['x']).self::pad($ec['y']));
    }

    private static function pad(string $integer): string
    {
        return str_pad(substr($integer, -32), 32, "\0", STR_PAD_LEFT);
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public static function origin(string $endpoint): ?string
    {
        return strlen($endpoint) <= 2048 && preg_match(
            '~^(https://(?:fcm\.googleapis\.com|updates\.push\.services\.mozilla\.com|web\.push\.apple\.com))/[A-Za-z0-9._:/%?&=+\-]+$~D',
            $endpoint, $match) ? $match[1] : null;
    }

    public function authorization(string $endpoint): string
    {
        $origin = self::origin($endpoint) ?? throw new InvalidArgumentException();
        $unsigned = self::encode('{"typ":"JWT","alg":"ES256"}').'.'.self::encode(json_encode(
            ['aud' => $origin, 'exp' => time() + 300, 'sub' => $this->subject], JSON_THROW_ON_ERROR));
        if (!openssl_sign($unsigned, $der, $this->key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Push signing failed.');
        }
        // OpenSSL produces a DER pair of integers. ES256 carries two fixed-width fields.
        $length = ord($der[3]);
        $signature = self::pad(substr($der, 4, $length)).self::pad(substr($der, 6 + $length));
        return 'vapid t='.$unsigned.'.'.self::encode($signature).', k='.$this->public;
    }

    public function send(string $endpoint, bool $urgent = false): int
    {
        $options = stream_context_create(['http' => ['method' => 'POST', 'follow_location' => 0,
            'timeout' => 4, 'ignore_errors' => true, 'header' => [
                'TTL: 60', 'Urgency: '.($urgent ? 'high' : 'normal'),'Content-Length: 0', 'Authorization: '.$this->authorization($endpoint),
            ]]]);
        $stream = @fopen($endpoint, 'rb', false, $options);
        if (!$stream) {
            return 0;
        }
        $status = stream_get_meta_data($stream)['wrapper_data'][0] ?? '';
        fclose($stream);
        return (int) (explode(' ', $status)[1] ?? 0);
    }
}
