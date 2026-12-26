<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

use RuntimeException;

// Host-local records never contain message bodies, credentials or terminal
// coordinates. Keep the directory private and durable across restarts.
final readonly class LocalDelivery
{
    private array $identity;

    public function __construct(
        private string $directory,
        private string $contact,
        private string $instance,
        private ?GuardedPrompt $prompt,
    ) {
        $this->identity = $this->directoryIdentity();
    }

    public function supports(string $contact, string $instance, ?string $delivery = null, ?int $guideAt = null): bool
    {
        return $this->prompt !== null && $this->contact === $contact && $this->instance === $instance
            && $this->identity === $this->directoryIdentity()
            && (!$this->prompt instanceof DeliveryReadiness || $this->prompt->ready($delivery, $guideAt));
    }

    public function submit(SubmissionRequest $request): Submission
    {
        if ($request->contact !== $this->contact || $request->instance !== $this->instance) {
            return Submission::Deferred;
        }
        if ($this->directoryIdentity() !== $this->identity) {
            return Submission::Unknown;
        }
        $path = $this->directory.'/'.$request->delivery;
        $mask = umask(0077);
        try {
            $file = @fopen($path, 'x+b');
        } finally {
            umask($mask);
        }
        if (!$file) {
            clearstatcache(true, $path);
            $stat = @lstat($path);
            if (!$stat || ($stat['mode'] & 0170000) !== 0100000 || $stat['nlink'] !== 1) {
                return Submission::Unknown;
            }
            $file = @fopen($path, 'r+b');
        }
        if (!$file) {
            return Submission::Unknown;
        }
        try {
            clearstatcache(true, $path);
            $named = @lstat($path);
            $opened = fstat($file);
            if (!$named || !$opened || $named['dev'] !== $opened['dev'] || $named['ino'] !== $opened['ino']
                || $opened['nlink'] !== 1 || $opened['uid'] !== $this->identity[2]
                || ($opened['mode'] & 0170022) !== 0100000 || !flock($file, LOCK_EX | LOCK_NB)) {
                return Submission::Unknown;
            }
            $size = fstat($file)['size'];
            if ($size > 0) {
                // A torn final record cannot be treated as a clean deferral.
                if (fseek($file, max(0, $size - 1024)) !== 0) {
                    return Submission::Unknown;
                }
                $tail = stream_get_contents($file);
                if (!$tail || !str_ends_with($tail, "\n")) {
                    return Submission::Unknown;
                }
                $lines = explode("\n", rtrim($tail, "\n"));
                $saved = json_decode(end($lines), true);
                if (!is_array($saved) || !is_string($saved['attempt'] ?? null)
                    || !is_int($saved['revision'] ?? null) || !is_string($saved['state'] ?? null)) {
                    return Submission::Unknown;
                }
                if (($saved['message'] ?? null) !== $request->message || ($saved['contact'] ?? null) !== $this->contact
                    || ($saved['instance'] ?? null) !== $this->instance) {
                    return Submission::Unknown;
                }
                if ($saved['attempt'] === $request->attempt) {
                    if ($saved['revision'] !== $request->revision) {
                        return Submission::Unknown;
                    }
                    return Submission::tryFrom($saved['state']) ?? Submission::Unknown;
                }
                if ($saved['state'] !== Submission::Deferred->value || $request->revision <= $saved['revision']) {
                    return Submission::Unknown;
                }
            }
            if ($request->deadline <= time() || $this->prompt === null) {
                $this->record($file, $request, Submission::Deferred);
                return Submission::Deferred;
            }
            // Until a conclusive outcome is durably saved, a crash here
            // prohibits any automatic repeat, even for a new attempt.
            $this->record($file, $request, Submission::Unknown);
            try {
                $outcome = $this->prompt->submitIfIdle($request);
            } catch (\Throwable) {
                return Submission::Unknown;
            }
            $this->record($file, $request, $outcome);
            return $outcome;
        } finally {
            fclose($file);
        }
    }

    /**
     * The prompt proved that this exact attempt never reached the client. Only then may the hub hand the same
     * message over again. Anything else keeps the record that forbids a repeat.
     */
    public function withdrawn(string $delivery, string $attempt): bool
    {
        if (!preg_match('/^[0-9a-f-]{36}$/D', $delivery) || $this->directoryIdentity() !== $this->identity) {
            return false;
        }
        $path = $this->directory.'/'.$delivery;
        clearstatcache(true, $path);
        $named = @lstat($path);
        $file = $named && ($named['mode'] & 0170022) === 0100000 && $named['nlink'] === 1 ? @fopen($path, 'r+b') : false;
        if (!$file) {
            return false;
        }
        try {
            $opened = fstat($file);
            if ($opened['ino'] !== $named['ino'] || $opened['dev'] !== $named['dev'] || $opened['uid'] !== $this->identity[2]
                || !flock($file, LOCK_EX | LOCK_NB) || fseek($file, max(0, $opened['size'] - 1024)) !== 0) {
                return false;
            }
            $tail = (string) stream_get_contents($file);
            $lines = explode("\n", rtrim($tail, "\n"));
            $saved = str_ends_with($tail, "\n") ? json_decode(end($lines), true) : null;
            if (!is_array($saved) || ($saved['attempt'] ?? null) !== $attempt || ($saved['contact'] ?? null) !== $this->contact
                || ($saved['instance'] ?? null) !== $this->instance || !is_int($saved['revision'] ?? null)) {
                return false;
            }
            // A confirmed submission is never undone, whatever is claimed later.
            if (($saved['state'] ?? null) === Submission::Unknown->value) {
                $this->append($file, ['state' => Submission::Deferred->value] + $saved);
                return true;
            }
            return ($saved['state'] ?? null) === Submission::Deferred->value;
        } finally {
            fclose($file);
        }
    }

    private function directoryIdentity(): array
    {
        clearstatcache(true, $this->directory);
        $stat = @lstat($this->directory);
        if (!$stat || ($stat['mode'] & 0170077) !== 0040000) {
            throw new RuntimeException('A private delivery directory is required.');
        }
        return [$stat['dev'], $stat['ino'], $stat['uid']];
    }

    private function record($file, SubmissionRequest $request, Submission $outcome): void
    {
        $this->append($file, [
            'message' => $request->message, 'contact' => $this->contact, 'instance' => $this->instance,
            'revision' => $request->revision, 'attempt' => $request->attempt, 'state' => $outcome->value,
        ]);
    }

    private function append($file, array $record): void
    {
        $json = json_encode($record, JSON_THROW_ON_ERROR)."\n";
        if (fseek($file, 0, SEEK_END) !== 0 || fwrite($file, $json) !== strlen($json) || !fsync($file)) {
            throw new RuntimeException('Cannot persist delivery record.');
        }
        // Persist the directory entry too before attempting any external effect.
        $directory = fopen($this->directory, 'r');
        if (!$directory || !fsync($directory)) {
            throw new RuntimeException('Cannot persist delivery directory.');
        }
        fclose($directory);
    }
}
