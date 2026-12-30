<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

use RuntimeException;
use Symfony\Component\Uid\Uuid;

/**
 * One writer per terminal lease. Replace a small snapshot instead of leaving an
 * unbounded log or exposing a half-written line to a diagnostic reader.
 */
final readonly class LocalPermissionJournal
{
    private const LIMIT = 128;
    private const MAX_BYTES = 65536;
    private array $directoryPin;
    private string $path;
    private string $instanceTag;

    public function __construct(private string $directory, string $contact, string $instance, private AgentClient $client)
    {
        if (!Uuid::isValid($contact) || !Uuid::isValid($instance)) throw new RuntimeException('Invalid audit binding.');
        $this->directoryPin = $this->pin();
        $this->path = $directory.'/permission-'.$contact.'.jsonl';
        $this->instanceTag = hash('sha256', $instance);
    }

    private function pin(): array
    {
        clearstatcache(true, $this->directory);
        $stat = @lstat($this->directory);
        if (!$stat || ($stat['mode'] & 0170077) !== 0040000) throw new RuntimeException('Invalid ledger.');
        return [$stat['dev'], $stat['ino'], $stat['uid']];
    }

    public function record(string $occurrence, PermissionEvent $event, ?string $ticket, ?int $choice,
        ?int $digit, int $elapsed): void
    {
        if (!Uuid::isValid($occurrence) || ($ticket !== null && !preg_match('/^[a-f0-9]{64}$/D', $ticket))
            || ($choice !== null && ($choice < 1 || $choice > 9))
            || ($digit !== null && ($digit !== $choice || $choice === null))
            || $elapsed < 0 || $this->directoryPin !== $this->pin()) {
            throw new RuntimeException('Invalid permission event.');
        }
        $entry = array_filter([
            'unix_ms'=>(int) floor(microtime(true)*1000), 'elapsed_ms'=>$elapsed,
            'client'=>$this->client->value, 'instance_hash'=>$this->instanceTag,
            'occurrence'=>$occurrence, 'event'=>$event->value,
            'ticket_hash'=>$ticket, 'choice'=>$choice, 'key'=>$digit,
        ], static fn ($value) => $value !== null);
        $lines = $this->history();
        $lines[] = json_encode($entry, JSON_THROW_ON_ERROR);
        $data = implode("\n", array_slice($lines, -self::LIMIT))."\n";
        if (strlen($data) > self::MAX_BYTES) throw new RuntimeException('Permission journal too large.');
        $this->replace($data);
    }

    private function history(): array
    {
        clearstatcache(true, $this->path);
        $stat = @lstat($this->path);
        if (!$stat) return [];
        if (($stat['mode'] & 0170777) !== 0100600 || $stat['nlink'] !== 1 || $stat['uid'] !== $this->directoryPin[2]
            || $stat['size'] > self::MAX_BYTES) throw new RuntimeException('Unsafe permission journal.');
        $file = @fopen($this->path, 'rb');
        if (!$file) throw new RuntimeException('Unreadable permission journal.');
        try {
            $opened = fstat($file);
            if (!$opened || $opened['ino'] !== $stat['ino'] || $opened['dev'] !== $stat['dev']
                || ($data = stream_get_contents($file, self::MAX_BYTES)) === false || strlen($data) !== $stat['size']) {
                throw new RuntimeException('Changed permission journal.');
            }
            return explode("\n", rtrim($data, "\n"));
        } finally {
            fclose($file);
        }
    }

    private function replace(string $data): void
    {
        $path = $this->path.'.'.bin2hex(random_bytes(8));
        $mask = umask(0077);
        try {
            $file = @fopen($path, 'xb');
        } finally {
            umask($mask);
        }
        if (!$file) throw new RuntimeException('Cannot start journal update.');
        try {
            if (fwrite($file, $data) !== strlen($data) || !fflush($file)
                || $this->directoryPin !== $this->pin() || !@rename($path, $this->path)) {
                throw new RuntimeException('Cannot finish journal update.');
            }
        } catch (\Throwable $error) {
            @unlink($path);
            throw $error;
        } finally {
            fclose($file);
        }
    }
}
