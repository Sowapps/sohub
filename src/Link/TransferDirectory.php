<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

use Symfony\Component\Uid\Uuid;

/** One local selection for the entire submission, including batches and text fallback. */
final readonly class TransferDirectory
{
    // Keep the original directory open so its inode cannot be reused during a download.
    private function __construct(private string $path, private array $identity, private mixed $handle) {}

    public static function resolve(?string $ledger, string $contact): ?self
    {
        $path = '/tmp';
        clearstatcache(true);
        if ($ledger !== null) {
            if (!Uuid::isValid($contact) || (string) Uuid::fromString($contact) !== $contact
                || is_link($ledger) || !is_dir($ledger) || !($ledger = realpath($ledger))) return null;
            // Ledger readers only accept delivery records and sockets. Keep settings beside it.
            $profile = dirname($ledger);
            $setting = $ledger.'.'.$contact.'.transfer';
            $named = @lstat($setting);
            if (!$named && !is_executable($profile)) return null;
            if ($named) {
                if (@fileowner($profile) !== posix_geteuid() || (@fileperms($profile) & 0022)
                    || ($named['mode'] & 0170077) !== 0100000 || $named['uid'] !== posix_geteuid()
                    || $named['nlink'] !== 1 || $named['size'] > 4096 || !$stream = @fopen($setting, 'rb')) return null;
                try {
                    $open = fstat($stream);
                    $line = stream_get_contents($stream, 4097);
                    clearstatcache(true);
                    $current = @lstat($setting);
                    if (!$open || !$current || $line === false || strlen($line) !== $named['size']) return null;
                    foreach (['dev','ino','mode','uid','nlink','size','mtime','ctime'] as $key) {
                        if ($open[$key] !== $named[$key] || $current[$key] !== $named[$key]) return null;
                    }
                } finally {
                    fclose($stream);
                }
                $line = preg_replace('/\r?\n$/D', '', $line);
                if ($line === '' || !self::printable($line)) return null;
                $path = $line[0] === '/' ? $line : $profile.'/'.$line;
            }
        }
        if (is_link(rtrim($path, '/')) || !($path = realpath($path)) || !self::printable($path)
            || !is_writable($path) || !is_executable($path) || !($identity = self::directory($path))) return null;
        $handle = @fopen($path, 'rb');
        if (!$handle || !($stat = fstat($handle)) || [$stat['dev'],$stat['ino']] !== $identity) return null;
        return new self($path, $identity, $handle);
    }

    private static function printable(string $path): bool
    {
        return preg_match('/[\p{C}\p{Zl}\p{Zp}]/u', $path) === 0;
    }

    private static function directory(string $path): ?array
    {
        if (!str_starts_with($path, '/') || !self::printable($path)) return null;
        clearstatcache(true);
        $stat = @lstat($path);
        if (!$stat || ($stat['mode'] & 0170000) !== 0040000 || realpath($path) !== $path) return null;
        if ($path === '/tmp') {
            // The host's conventional scratch directory can have a mapped owner in a user namespace.
            if (!($stat['mode'] & 01000)) return null;
        } elseif ($stat['uid'] !== posix_geteuid() || ($stat['mode'] & 0077)) return null;
        return [$stat['dev'], $stat['ino']];
    }

    /** @return array{string,array}|null Absolute name and private checkpoint proof. */
    public function store(string $extension, string $bytes): ?array
    {
        if (!in_array($extension, ['png','jpg','webp','txt','bin'], true)
            || self::directory($this->path) !== $this->identity) return null;
        $file = $this->path.'/sohub-'.bin2hex(random_bytes(16)).'.'.$extension;
        $mask = umask(0077);
        try {
            $stream = @fopen($file, 'xb');
        } finally {
            umask($mask);
        }
        if (!$stream) return null;
        try {
            $stat = fstat($stream);
            if (!$stat) return null;
            $proof = ['directory'=>$this->identity, 'file'=>[$stat['dev'], $stat['ino']],
                'digest'=>hash('sha256', $bytes), 'size'=>strlen($bytes)];
            if (!self::matches($file, $proof) || @fwrite($stream, $bytes) !== strlen($bytes)
                || !@fflush($stream) || !self::matches($file, $proof)) {
                if (self::matches($file, $proof)) @unlink($file);
                return null;
            }
            return [$file, $proof];
        } finally {
            fclose($stream);
        }
    }

    public static function matches(string $file, ?array $proof): bool
    {
        if (!$proof || !preg_match('~/sohub-[a-f0-9]{32}\.(?:txt|png|jpg|webp|bin)$~D', $file)
            || !($directory = self::directory(dirname($file))) || $directory !== ($proof['directory'] ?? null)) return false;
        $stat = @lstat($file);
        return $stat && ($stat['mode'] & 0170777) === 0100600 && $stat['nlink'] === 1
            && $stat['uid'] === posix_geteuid() && [$stat['dev'], $stat['ino']] === ($proof['file'] ?? null);
    }

    public static function remove(string $file, ?array $proof): void
    {
        // A replaced file may reuse the inode. Never sweep a directory or consult the new setting.
        if (self::matches($file, $proof) && @filesize($file) === ($proof['size'] ?? null)
            && @hash_file('sha256', $file) === ($proof['digest'] ?? null) && self::matches($file, $proof)) {
            @unlink($file);
        }
    }
}
