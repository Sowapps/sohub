<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use RuntimeException;

// Versioned framing around libsodium secretstream. Only the PostgreSQL
// custom archive is inside the stream. Key material is supplied separately.
final class Backup
{
    private const string MAGIC = "SOHUBDB\x01";
    private const int CHUNK = 65536;

    public static function seal($source, $destination, #[\SensitiveParameter] string $key): void
    {
        [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
        self::write($destination, self::MAGIC.$header);
        while (!feof($source)) {
            $chunk = fread($source, self::CHUNK);
            if ($chunk === false || ($chunk === '' && !feof($source))) {
                throw new RuntimeException('Cannot read the PostgreSQL archive.');
            }
            if ($chunk !== '') {
                self::frame($destination, $state, $chunk, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE);
            }
        }
        self::frame($destination, $state, '', SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
    }

    public static function open($source, #[\SensitiveParameter] string $key, $destination = null): void
    {
        if (!rewind($source) || self::read($source, strlen(self::MAGIC)) !== self::MAGIC) {
            throw new RuntimeException('Unsupported backup format.');
        }
        $header = self::read($source, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
        $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $key);
        $minimum = SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES;
        while (true) {
            $length = unpack('N', self::read($source, 4))[1];
            if ($length < $minimum || $length > $minimum + self::CHUNK) {
                throw new RuntimeException('Invalid backup frame.');
            }
            $frame = sodium_crypto_secretstream_xchacha20poly1305_pull($state, self::read($source, $length), self::MAGIC);
            if ($frame === false) {
                throw new RuntimeException('Backup authentication failed.');
            }
            [$plain, $tag] = $frame;
            if ($tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) {
                if ($plain !== '' || fread($source, 1) !== '' || !feof($source)) {
                    throw new RuntimeException('Unexpected data at end of backup.');
                }
                return;
            }
            if ($tag !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE || $plain === '') {
                throw new RuntimeException('Invalid backup record.');
            }
            if ($destination !== null) {
                self::write($destination, $plain);
            }
        }
    }

    private static function frame($destination, #[\SensitiveParameter] string &$state, string $chunk, int $tag): void
    {
        $encrypted = sodium_crypto_secretstream_xchacha20poly1305_push($state, $chunk, self::MAGIC, $tag);
        self::write($destination, pack('N', strlen($encrypted)).$encrypted);
    }

    private static function read($source, int $length): string
    {
        $bytes = stream_get_contents($source, $length);
        if ($bytes === false || strlen($bytes) !== $length) {
            throw new RuntimeException('Incomplete backup.');
        }
        return $bytes;
    }

    private static function write($destination, string $bytes): void
    {
        for ($offset = 0; $offset < strlen($bytes); $offset += $written) {
            $written = fwrite($destination, substr($bytes, $offset));
            if (!$written) {
                throw new RuntimeException('Failed to write backup stream.');
            }
        }
    }
}
