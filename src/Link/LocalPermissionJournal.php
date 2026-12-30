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
    private string $sessionTag;

    public function __construct(private string $directory, string $contact, string $instance, private AgentClient $client,
        string $threadKey)
    {
        if (!Uuid::isValid($contact) || !Uuid::isValid($instance) || !preg_match('/^[a-f0-9]{64}$/D', $threadKey)) {
            throw new RuntimeException('Invalid audit binding.');
        }
        $this->directoryPin = $this->pin();
        $this->path = $directory.'/permission-'.$contact.'.jsonl';
        $this->instanceTag = hash('sha256', $instance);
        $this->sessionTag = hash('sha256', "permission.v1/$contact/$client->value/$threadKey");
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
            'session_hash'=>$this->sessionTag,
            'occurrence'=>$occurrence, 'event'=>$event->value,
            'ticket_hash'=>$ticket, 'choice'=>$choice, 'key'=>$digit,
        ], static fn ($value) => $value !== null);
        $lines = $this->history();
        $lines[] = json_encode($entry, JSON_THROW_ON_ERROR);
        $data = implode("\n", array_slice($lines, -self::LIMIT))."\n";
        if (strlen($data) > self::MAX_BYTES) throw new RuntimeException('Permission journal too large.');
        $this->replace($data);
    }

    /** A reconnect can change the lease. Only the original lease can supply evidence for its claim. */
    public function latest(): ?array
    {
        try {
            if ($this->pin() !== $this->directoryPin) return null;
            $later = [];
            foreach (array_reverse($this->history()) as $line) {
                $row = json_decode($line, true, 4, JSON_THROW_ON_ERROR);
                if (!is_array($row) || json_encode($row, JSON_THROW_ON_ERROR) !== $line) return null;
                if (($row['session_hash'] ?? null) !== $this->sessionTag) continue;
                if (($row['client'] ?? null) !== $this->client->value || !is_string($row['event'] ?? null)
                    || !PermissionEvent::tryFrom($row['event'])) return null;
                if ($row['event'] === PermissionEvent::Claimed->value) {
                    return self::summarize($row, array_reverse($later));
                }
                $later[] = $row;
            }
        } catch (RuntimeException|\JsonException) {
            // A changed file or an unreadable tail cannot establish the latest decision.
        }
        return null;
    }

    private static function summarize(array $claim, array $later): ?array
    {
        $choice = $claim['choice'] ?? null;
        if (!is_int($choice) || $choice < 1 || $choice > 9 || array_key_exists('key', $claim)
            || !is_int($claim['unix_ms'] ?? null) || $claim['unix_ms'] <= 0
            || !is_int($claim['elapsed_ms'] ?? null) || $claim['elapsed_ms'] < 0
            || !is_string($claim['occurrence'] ?? null) || !Uuid::isValid($claim['occurrence'])) return null;
        foreach (['instance_hash','ticket_hash'] as $field) {
            if (!is_string($claim[$field] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $claim[$field])) return null;
        }
        $summary = ['at_ms'=>$claim['unix_ms'], 'choice'=>$choice, 'key'=>null,
            'signal'=>null, 'observation'=>null, 'report'=>null];
        $elapsed = $claim['elapsed_ms'];
        foreach ($later as $row) {
            if (($row['instance_hash'] ?? null) !== $claim['instance_hash']
                || ($row['occurrence'] ?? null) !== $claim['occurrence']
                || ($row['ticket_hash'] ?? null) !== $claim['ticket_hash']) continue;
            if (($row['choice'] ?? null) !== $choice || !is_int($row['elapsed_ms'] ?? null)
                || $row['elapsed_ms'] < $elapsed) return null;
            $elapsed = $row['elapsed_ms'];
            $event = PermissionEvent::from($row['event']);
            $field = match ($event) {
                PermissionEvent::SignalAttempt, PermissionEvent::SignalAccepted, PermissionEvent::SignalRefused,
                    PermissionEvent::SignalUnknown => 'signal',
                PermissionEvent::NotSent, PermissionEvent::Unconfirmed, PermissionEvent::EditorObserved,
                    PermissionEvent::IdenticalMenu, PermissionEvent::DifferentMenu, PermissionEvent::SuccessorMenu => 'observation',
                PermissionEvent::Reported, PermissionEvent::ReportLost => 'report',
                default => null,
            };
            if (!$field) continue;
            if ($summary['report'] !== null || ($field !== 'report' && $summary['observation'] !== null)) return null;
            if ($field === 'signal') {
                if (($row['key'] ?? null) !== $choice || ($summary['signal'] !== null &&
                    ($summary['signal'] !== PermissionEvent::SignalAttempt->value || $event === PermissionEvent::SignalAttempt))) return null;
                $summary['key'] = $choice;
            } elseif (array_key_exists('key', $row)) return null;
            $summary[$field] = $event->value;
        }
        return $summary;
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
