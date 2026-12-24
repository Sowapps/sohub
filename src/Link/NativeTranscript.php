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

    public function threadKey(): string
    {
        $this->verify();
        return hash('sha256', 'sohub.thread.v1/'.$this->editor->client->value.'/'.strtolower($this->thread));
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
        // A live writer can append during inspection. Read only the new suffix once
        // more and still require an exact boundary before trusting the turn.
        for ($pass = 0; $pass < 2; ++$pass) {
            if (!$this->scanRoot()) return null;
            if (fstat($this->stream)['size'] === $this->probe) {
                return $this->seen && $this->started < $accepted ? $this->root : null;
            }
        }
        return null;
    }

    private function scanRoot(): bool
    {
        // A long task can produce more than one line window. Track only the
        // latest root and user receipt, independently of the reply cursor.
        $size = fstat($this->stream)['size'];
        if ($size < $this->probe || fseek($this->stream, $this->probe) !== 0) {
            return false;
        }
        if ($this->probe === 0 && $size > 33554432) {
            if (fseek($this->stream, $size - 33554432) !== 0 || !fgets($this->stream, self::LINE_LIMIT + 1)) {
                return false;
            }
            $this->probe = ftell($this->stream);
        }
        while ($this->probe < $size) {
            $line = fgets($this->stream, self::LINE_LIMIT + 1);
            if (!$line || !str_ends_with($line, "\n")) {
                return false;
            }
            $this->probe += strlen($line);
            if (!str_contains($line, '"event_msg"')) {
                continue;
            }
            $entry = json_decode($line, true, 64);
            if (!is_array($entry)) {
                $this->root = null;
                return false;
            }
            if (($entry['type'] ?? null) !== 'event_msg') {
                continue;
            }
            $event = $entry['payload'] ?? [];
            $type = $event['type'] ?? '';
            if (($event['thread_id'] ?? $this->thread) !== $this->thread
                || in_array($type, ['task_complete','task_aborted','turn_aborted'], true)) {
                $this->root = null;
            } elseif ($type === 'task_started') {
                $id = $event['turn_id'] ?? '';
                $this->root = Uuid::isValid($id) && ($event['root_turn_id'] ?? null) === $id
                    && ($event['turn_attribution']['turn_trigger'] ?? null) === 'user'
                    && is_int($event['started_at'] ?? null) ? $id : null;
                $this->started = $this->root ? $event['started_at'] : 0;
                $this->seen = false;
            } elseif ($type === 'item_completed' && ($event['item']['type'] ?? null) === 'UserMessage') {
                if (($event['turn_id'] ?? '') !== $this->root) {
                    $this->root = null;
                }
                $this->seen = true;
            }
        }
        return true;
    }

    private int $probe = 0;
    private ?string $root = null;
    private int $started = 0;
    private bool $seen = false;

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

    private function seekEnd(): void
    {
        $this->verify();
        $size = fstat($this->stream)['size'];
        if (!$size || fseek($this->stream, $size - 1) !== 0 || fgetc($this->stream) !== "\n") {
            throw new RuntimeException('Incomplete transcript boundary.');
        }
        $this->position = $size;
    }

    public function begin(SubmissionRequest $request, string $literal, ?string $running = null): ClientTurn
    {
        $this->seekEnd();
        return new ClientTurn($request->message, $this->editor->client, $this->thread, $literal, $running);
    }

    // Pending follow-ups share a single, ordered read cursor. Only establish
    // a new boundary when there is no preceding remote reply left to read.
    public function followUp(SubmissionRequest $request, string $literal, ?string $localRoot): ClientTurn
    {
        if ($localRoot !== null) {
            $this->seekEnd();
        }
        return new ClientTurn($request->message, AgentClient::Codex, $this->thread, $literal, after: $localRoot);
    }

    // Reconstruct only the confirmed active input, never write it to the pane again.
    public function recover(array $pin): ClientTurn
    {
        $this->verify();
        $offset = $pin['offset'];
        if ($this->editor->client !== AgentClient::Codex || $this->position || !is_int($offset) || $offset < 0
            || fseek($this->stream, $offset) !== 0 || !Uuid::isValid($pin['message'])
            || !hash_equals($pin['literal'], hash('sha256', $pin['line']))) {
            throw new RuntimeException('Unexpected client input.');
        }
        if (isset($pin['queued_thread'])) {
            if (!hash_equals($this->threadKey(), $pin['queued_thread']) || !Uuid::isValid($pin['queued_after'])
                || $offset < 1 || fseek($this->stream, $offset-1) !== 0 || fgetc($this->stream) !== "\n") {
                throw new RuntimeException('Invalid native queue boundary.');
            }
            // Continue reading after the private root. No new paste or synthetic receipt.
            $this->position = $offset;
            return new ClientTurn($pin['message'], AgentClient::Codex, $this->thread, $pin['line'], after: $pin['queued_after']);
        }
        $this->position = $offset;
        $turn = new ClientTurn($pin['message'], $this->editor->client, $this->thread, $pin['line']);
        do {
            $before = $this->position;
            $this->read($turn);
        } while (!$turn->received() && $before < $this->position);
        if (!$turn->received()) {
            throw new RuntimeException('Missing client receipt.');
        }
        return $turn;
    }

    public function read(ClientTurn $turn): void
    {
        $this->verify();
        if (fseek($this->stream, $this->position) !== 0) {
            throw new RuntimeException('Unreadable client log.');
        }
        for ($count = 0; $count < 128 && !$turn->complete(); ++$count) {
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
