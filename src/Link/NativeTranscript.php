<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

use RuntimeException;
use Symfony\Component\Uid\Uuid;

// Linux, host only. Open the selected existing file once. Start each turn
// at its current EOF, including when a session has extensive local history.
final class NativeTranscript
{
    private const int LINE_LIMIT = 2097152;
    private readonly mixed $stream;
    private readonly string $thread;
    private int $position = 0;

    public function __construct(public readonly TmuxEditor $editor, private readonly string $file)
    {
        clearstatcache(true);
        if (realpath($file) !== $file || !is_file($file) || !str_ends_with($file, '.jsonl')
            || !Uuid::isValid($id = substr($file, -42, 36)) || !($stream = @fopen($file, 'rb'))) {
            throw new RuntimeException('An existing local client transcript is required.');
        }
        $this->stream = $stream;
        $this->thread = $id;
        $this->verify();
    }

    public function feed(DeliveryTransport $host, TmuxSession $session): SessionFeed
    {
        $this->verify();
        return new SessionFeed($host, $session->contact, $session->instance, $this->editor->client,
            $this->thread, $this->stream, $this->verify(...));
    }

    public function verify(): void
    {
        clearstatcache(true);
        $named = @lstat($this->file);
        $open = fstat($this->stream);
        if (!$named || !$open || $open['dev'] !== $named['dev'] || $open['ino'] !== $named['ino']
            || $open['size'] < $this->position || $open['nlink'] !== 1 || realpath($this->file) !== $this->file
            || !$this->editor->owns($this->file, $this->thread)) {
            throw new RuntimeException('Client transcript binding changed.');
        }
    }

    // A colored empty input also appears during long-running tasks. A terminal
    // prompt alone is insufficient evidence that the current turn has finished.
    public function idle(): bool
    {
        if ($this->editor->client !== AgentClient::Codex) {
            return true;
        }
        $size = fstat($this->stream)['size'];
        $start = max(0, $size - self::LINE_LIMIT);
        if (fseek($this->stream, $start) !== 0) {
            return false;
        }
        $tail = stream_get_contents($this->stream, self::LINE_LIMIT);
        if (!$tail || !str_ends_with($tail, "\n")) {
            return false;
        }
        $lines = explode("\n", $tail);
        for ($i = count($lines) - 2; $i >= ($start ? 1 : 0); --$i) {
            $entry = json_decode($lines[$i], true, 64);
            if (!is_array($entry)) {
                return false;
            }
            if (($entry['type'] ?? null) !== 'event_msg') {
                continue;
            }
            $event = $entry['payload'] ?? [];
            $type = $event['type'] ?? null;
            if ($type === 'task_complete') {
                return Uuid::isValid($event['turn_id'] ?? '')
                    && ($event['root_turn_id'] ?? null) === $event['turn_id']
                    && ($event['thread_id'] ?? $this->thread) === $this->thread;
            }
            if (in_array($type, ['task_started', 'turn_aborted', 'task_aborted', 'user_message'], true)) {
                return false;
            }
        }
        return false;
    }

    // A turn that began in or after the acceptance second is ambiguous.
    // Require a root Codex user turn with no later completion or interruption.
    public function running(int $accepted): ?string
    {
        if ($this->editor->client !== AgentClient::Codex) {
            return null;
        }
        $this->verify();
        $start = max(0, fstat($this->stream)['size'] - self::LINE_LIMIT);
        if (fseek($this->stream, $start) !== 0) {
            return null;
        }
        $tail = stream_get_contents($this->stream, self::LINE_LIMIT);
        if (!$tail || !str_ends_with($tail, "\n")) {
            return null;
        }
        $lines = explode("\n", $tail);
        $user = null;
        for ($i = count($lines) - 2; $i >= ($start ? 1 : 0); --$i) {
            $entry = json_decode($lines[$i], true, 64);
            if (!is_array($entry)) {
                return null;
            }
            if (($entry['type'] ?? null) !== 'event_msg') {
                continue;
            }
            $event = $entry['payload'] ?? [];
            $type = $event['type'] ?? '';
            if (($event['thread_id'] ?? $this->thread) !== $this->thread
                || in_array($type, ['task_complete','task_aborted','turn_aborted'], true)) {
                return null;
            }
            if ($type === 'item_completed' && ($event['item']['type'] ?? null) === 'UserMessage') {
                $user ??= $event['turn_id'] ?? '';
            }
            if ($type === 'task_started') {
                $id = $event['turn_id'] ?? '';
                return $user === $id && Uuid::isValid($id) && ($event['root_turn_id'] ?? null) === $id
                    && ($event['turn_attribution']['turn_trigger'] ?? null) === 'user'
                    && is_int($event['started_at'] ?? null) && $event['started_at'] < $accepted ? $id : null;
            }
        }
        return null;
    }

    public function position(): int
    {
        return $this->position;
    }

    public function resume(int $position): void
    {
        if ($position < 0 || $position > $this->position) {
            throw new RuntimeException('Invalid transcript position.');
        }
        $this->position = $position;
    }

    public function begin(SubmissionRequest $request, string $literal, ?string $running = null): ClientTurn
    {
        $this->verify();
        $size = fstat($this->stream)['size'];
        if (!$size || fseek($this->stream, $size - 1) !== 0 || fgetc($this->stream) !== "\n") {
            throw new RuntimeException('Incomplete transcript boundary.');
        }
        $this->position = $size;
        return new ClientTurn($request->message, $this->editor->client, $this->thread, $literal, $running);
    }

    public function read(ClientTurn $turn): void
    {
        $this->verify();
        if (fseek($this->stream, $this->position) !== 0) {
            throw new RuntimeException('Unreadable client log.');
        }
        for ($count = 0; $count < 128 && $turn->answer() === null; ++$count) {
            $line = fgets($this->stream, self::LINE_LIMIT + 1);
            if ($line === false || !str_ends_with($line, "\n")) {
                if ($line !== false && strlen($line) >= self::LINE_LIMIT) {
                    throw new RuntimeException('Client event too large.');
                }
                break;
            }
            $this->position += strlen($line);
            $turn->append(json_decode($line, true, 64, JSON_THROW_ON_ERROR));
        }
    }
}
