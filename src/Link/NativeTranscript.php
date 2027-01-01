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
    // Codex can include a full replacement history in one compaction record.
    // Keep room for the previous newline in a reverse scan window.
    private const int CODEX_LIMIT = self::WINDOW - 1;

    private static function largeCompaction(string $line): bool
    {
        $entry = json_decode($line, false, 64);
        return ($entry->type ?? null) === 'compacted'
            && is_string($entry->payload->message ?? null)
            && (!isset($entry->payload->replacement_history) || is_array($entry->payload->replacement_history));
    }
    private readonly mixed $stream;
    private readonly string $thread;
    private int $position = 0;
    private int $watched = 0;
    /** @var array{string,int}|null */
    private ?array $working = null;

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

    public function feed(DeliveryTransport $host, HostSession $session): SessionFeed
    {
        $this->verify();
        return new SessionFeed($host, $session->contact, $session->instance, $this->editor->client,
            $this->thread, $this->stream, $this->verify(...));
    }

    // A sampled draft or permission must never survive a retry delay.
    public function verify(bool $beforeWrite = false): void
    {
        $verified = $beforeWrite ? $this->binding() : BindingProbe::confirm($this->binding(...));
        if ($verified === null) throw new BindingUnavailable('Client transcript ownership unavailable.');
        if (!$verified) throw new RuntimeException('Client transcript binding changed.');
    }

    private function binding(): ?bool
    {
        clearstatcache(true);
        $named = @lstat($this->file);
        $open = fstat($this->stream);
        if (!$named || !$open || $open['dev'] !== $named['dev'] || $open['ino'] !== $named['ino']
            || $open['size'] < $this->position || $open['nlink'] !== 1 || realpath($this->file) !== $this->file) {
            return false;
        }
        return $this->editor->owns($this->file, $this->thread);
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
        return self::idleTail($tail, $start, $this->thread, $this->stream, $this->abortCheck)
            && fstat($this->stream)['size'] === $size;
    }

    private array $abortCheck = [];

    private static function idleTail(string $tail, int $offset, string $thread, mixed $stream, array &$checked = []): bool
    {
        $lines = explode("\n", $tail);
        $cursor = $offset + strlen($tail);
        for ($i = count($lines) - 2; $i >= ($offset ? 1 : 0); --$i) {
            $cursor -= strlen($lines[$i]) + 1;
            $entry = json_decode($lines[$i], true, 64);
            if (!is_array($entry)) {
                return false;
            }
            if (($entry['type'] ?? null) !== 'event_msg') {
                continue;
            }
            $event = $entry['payload'] ?? [];
            $type = $event['type'] ?? null;
            // Codex ends an explicitly interrupted root without task_complete.
            // This settles availability only. It never completes a reply, and
            // injection still requires an empty verified editor on this client.
            if ($type === 'task_complete' || ($type === 'turn_aborted' && ($event['reason'] ?? '') === 'interrupted')) {
                $id = $event['turn_id'] ?? null;
                if (!is_string($id) || !Uuid::isValid($id) || ($event['root_turn_id'] ?? null) !== $id
                    || (array_key_exists('thread_id', $event) && $event['thread_id'] !== $thread)) return false;
                if ($type === 'task_complete') return true;
                // A late abort of A must not release a more recent root B. Search
                // beyond the tail for long turns, once per immutable boundary.
                if (($checked[0] ?? null) === [$cursor,$id]) return $checked[1];
                $checked = [[$cursor,$id],false];
                try {
                    $floor = max(0, $cursor-self::REACH);
                    $at = self::lastLifecycle($stream, $cursor, $floor, !$floor);
                    if ($at === null || fseek($stream, $at) !== 0) return false;
                    $prior = json_decode((string) fgets($stream, self::LINE_LIMIT+1), true, 64)['payload'] ?? [];
                    return $checked[1] = ($prior['type'] ?? null) === 'task_started'
                        && ($prior['turn_id'] ?? null) === $id && ($prior['root_turn_id'] ?? null) === $id
                        && (!array_key_exists('thread_id', $prior) || $prior['thread_id'] === $thread);
                } catch (RuntimeException) {
                    return false;
                }
            }
            if (in_array($type, ['task_started', 'turn_aborted', 'task_aborted', 'user_message'], true)
                || ($type === 'item_completed' && ($event['item']['type'] ?? null) === 'UserMessage')) {
                return false;
            }
        }
        return false;
    }

    // A turn that began in or after the acceptance second is ambiguous.
    // Require a root Codex user turn with no later completion or interruption.
    public function running(int $accepted, bool $beforeWrite = false): ?string
    {
        $this->verify($beforeWrite);
        if ($this->editor->client === AgentClient::Claude) {
            return $this->claudeTurn($accepted);
        }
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

    // The latest human input without its native end of turn. Slash commands and
    // interruptions can leave one behind, so the caller also requires a busy screen.
    private function claudeTurn(int $accepted): ?string
    {
        $size = fstat($this->stream)['size'];
        if ($size < $this->watched || fseek($this->stream, $this->watched) !== 0) {
            return null;
        }
        while (($line = fgets($this->stream, self::LINE_LIMIT + 1)) !== false) {
            if (!str_ends_with($line, "\n")) {
                $length = $this->skipLine(strlen($line));
                if ($length === null) {
                    break;
                }
                // A large tool result stays inside its turn. Anything else that long could start another one.
                $this->watched += $length;
                if (!str_contains($line, '"tool_result"')) {
                    $this->working = null;
                }
                continue;
            }
            $this->watched += strlen($line);
            if (!str_contains($line, '"turn_duration"') && !str_contains($line, '"type":"user"')) {
                continue;
            }
            $entry = json_decode($line, true, 64);
            if (!is_array($entry) || ($entry['sessionId'] ?? null) !== $this->thread || ($entry['isSidechain'] ?? false)) {
                continue;
            }
            if (($entry['type'] ?? null) === 'system' && ($entry['subtype'] ?? null) === 'turn_duration') {
                $this->working = null;
            } elseif (($entry['type'] ?? null) === 'user' && !($entry['isMeta'] ?? false) && !($entry['isCompactSummary'] ?? false) && Uuid::isValid($entry['uuid'] ?? '')) {
                if (ClientTurn::interruption($entry)) {
                    $this->working = null;
                    continue;
                }
                $body = $entry['message']['content'] ?? null;
                $kinds = is_array($body) ? array_column($body, 'type') : [];
                if (is_string($body) || ($kinds && !in_array('tool_result', $kinds, true))) {
                    $this->working = [$entry['uuid'], (int) strtotime($entry['timestamp'] ?? '')];
                }
            }
        }
        return $this->working && $this->working[1] <= $accepted ? $this->working[0] : null;
    }

    /** Length of an oversized line already read in part, or null while it is still being written. */
    private function skipLine(int $length): ?int
    {
        if ($length < self::LINE_LIMIT) {
            return null;
        }
        while (($part = fgets($this->stream, self::LINE_LIMIT + 1)) !== false) {
            $length += strlen($part);
            if (str_ends_with($part, "\n")) {
                return $length;
            }
        }
        return null;
    }

    /** Has every complete record been read? */
    public function settled(): bool
    {
        return $this->size() === $this->position;
    }

    private function scanRoot(): bool
    {
        // A long task can produce more than one line window. Track only the
        // latest root and user receipt, independently of the reply cursor.
        $size = fstat($this->stream)['size'];
        if ($size < $this->probe) {
            return false;
        }
        // Locate the latest lifecycle line once. A root older than the current
        // tail is found by bounded backward windows, then verified forward. An
        // unproven or ambiguous history is refused and never guessed.
        if (!$this->located) {
            if ($size === $this->refused) {
                return false;
            }
            if ($size > self::TAIL) {
                $floor = max($this->barren, $size - self::REACH);
                try {
                    $found = self::lastLifecycle($this->stream, $size, $floor, $floor === $this->barren);
                } catch (RuntimeException) {
                    $this->refused = $size;
                    return false;
                }
                if ($found === null) {
                    // Remember the exhausted range. A later poll reads only the new suffix.
                    $this->barren = $size;
                    return false;
                }
                $this->probe = $found;
            }
            $this->located = true;
        }
        if (fseek($this->stream, $this->probe) !== 0) {
            return false;
        }
        while ($this->probe < $size) {
            $line = fgets($this->stream, self::CODEX_LIMIT + 1);
            if (!$line || !str_ends_with($line, "\n")) {
                return false;
            }
            if (strlen($line) > self::LINE_LIMIT && !self::largeCompaction($line)) {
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

    /**
     * Offset of the line starting the last task lifecycle event within $floor..$size,
     * or null if the searched range has none. Reads bounded windows backwards, so memory
     * stays small. Throws on an unterminated end, an oversized line or invalid JSON.
     * @param bool $aligned Whether $floor is known to begin a line.
     */
    private static function lastLifecycle(mixed $stream, int $size, int $floor = 0, bool $aligned = true): ?int
    {
        if ($floor < 0 || $floor > $size || ($size > 0 && (fseek($stream, $size - 1) !== 0 || fgetc($stream) !== "\n"))) {
            throw new RuntimeException('Incomplete transcript boundary.');
        }
        $end = $size;
        while ($end > $floor) {
            $start = max($floor, $end - self::WINDOW);
            $length = $end - $start;
            if (fseek($stream, $start) !== 0 || strlen($buffer = (string) stream_get_contents($stream, $length)) !== $length) {
                throw new RuntimeException('Unreadable client log.');
            }
            $skip = 0;
            if ($start !== 0 && !($aligned && $start === $floor)) {
                // Discard the first, possibly partial line. The next window ends right before it.
                $newline = strpos($buffer, "\n");
                if ($newline === false || $newline + 1 >= $length) {
                    if ($start === $floor) {
                        return null;
                    }
                    throw new RuntimeException('Client event too large.');
                }
                $skip = $newline + 1;
            }
            $lines = explode("\n", $skip ? substr($buffer, $skip) : $buffer);
            unset($buffer);
            array_pop($lines);
            for ($cursor = $end, $i = count($lines) - 1; $i >= 0; --$i) {
                $cursor -= strlen($lines[$i]) + 1;
                if (strlen($lines[$i]) + 1 > self::LINE_LIMIT) {
                    if (strlen($lines[$i]) < self::CODEX_LIMIT && self::largeCompaction($lines[$i])) continue;
                    throw new RuntimeException('Client event too large.');
                }
                if (!preg_match('/"(?:task_started|task_complete|task_aborted|turn_aborted)"/', $lines[$i])) {
                    continue;
                }
                $entry = json_decode($lines[$i], true, 64);
                if (!is_array($entry)) {
                    throw new RuntimeException('Ambiguous client event.');
                }
                $type = is_array($entry['payload'] ?? null) ? ($entry['payload']['type'] ?? null) : null;
                if (($entry['type'] ?? null) === 'event_msg'
                    && in_array($type, ['task_started', 'task_complete', 'task_aborted', 'turn_aborted'], true)) {
                    return $cursor;
                }
            }
            $end = $start === $floor && $skip ? $floor : $start + $skip;
        }
        return null;
    }

    private const int TAIL = 33554432;
    private const int REACH = 268435456;
    private const int WINDOW = 4194304;
    private bool $located = false;
    private int $barren = 0;
    private int $refused = -1;
    private int $probe = 0;
    private ?string $root = null;
    private int $started = 0;
    private bool $seen = false;

    public function turnBuffer(int $fd, HostSession $session): TurnBuffer
    {
        $this->verify();
        $stat = fstat($this->stream);
        $stream = fopen("php://fd/$fd", 'r+b');
        return new TurnBuffer($stream, [$session->contact,$session->instance,$session->recipient,
            $this->threadKey(),$stat['dev'],$stat['ino']]);
    }

    public function restore(array $entry, bool $first): ClientTurn
    {
        $this->verify();
        if ($first) {
            $offset = $entry['offset'];
            if ($offset < 1 || fseek($this->stream,$offset-1) !== 0 || fgetc($this->stream) !== "\n") {
                throw new RuntimeException('Missing turn boundary.');
            }
            $this->position = $offset;
        }
        return new ClientTurn($entry['message'], $this->editor->client, $this->thread, $entry['literal'],
            $entry['running'], $entry['after']);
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

    /** Keep the existing cursor on guidance. Never seek past concurrent local input on a phone turn. */
    public function join(SubmissionRequest $request, string $literal, string $running, bool $behind): ClientTurn
    {
        if (!$behind) {
            $this->seekEnd();
        }
        return new ClientTurn($request->message, $this->editor->client, $this->thread, $literal, $running);
    }

    public function size(bool $beforeWrite = false): int
    {
        $this->verify($beforeWrite);
        return fstat($this->stream)['size'];
    }

    public function compactedSince(int $offset): bool
    {
        $end = $this->size();
        if ($end<=$offset || $end-$offset>self::CODEX_LIMIT || fseek($this->stream,$offset)!==0) return false;
        while (ftell($this->stream)<$end && ($line=fgets($this->stream,self::CODEX_LIMIT))!==false) {
            if (!str_ends_with($line,"\n")) return false;
            if (self::largeCompaction($line)) return true;
            $row = json_decode($line);
            if (($row->type ?? '')!=='event_msg') return false;
            $event = $row->payload->type ?? '';
            if ($event==='context_compacted') return true;
            if (!in_array($event, ['task_started','token_count'], true)) return false;
        }
        return false;
    }

    /** Bound transcript inspection to the two sides of a single manual press. */
    public function nextPermission(string $text, string $turn, int $press): bool
    {
        $end = $this->size();
        $start = max(0, $press - 65536);
        if ($end <= $press || $end - $press > 65536 || $this->running(time()+1) !== $turn
            || fseek($this->stream, $start) !== 0) return false;
        $slice = stream_get_contents($this->stream, $end - $start);
        if (!$slice || strlen($slice) !== $end - $start || $this->size() !== $end) return false;
        $before = substr($slice, 0, $press - $start);
        if ($start && ($newline = strpos($before, "\n")) !== false) $before = substr($before, $newline + 1);
        return PermissionTurnover::confirmed($this->editor->client, $this->thread, $turn, $text,
            $before, substr($slice, $press - $start));
    }

    /** Has Claude itself recorded this exact input in its queue since that point? */
    public function enqueued(string $literal, int $from): bool
    {
        $this->verify();
        if (fseek($this->stream, $from) !== 0) {
            return false;
        }
        while (($line = fgets($this->stream, self::LINE_LIMIT + 1)) !== false && str_ends_with($line, "\n")) {
            if (!str_contains($line, '"queue-operation"')) {
                continue;
            }
            $entry = json_decode($line, true, 16);
            if (($entry['type'] ?? null) === 'queue-operation' && ($entry['operation'] ?? null) === 'enqueue'
                && ($entry['sessionId'] ?? null) === $this->thread && ($entry['content'] ?? null) === $literal) {
                return true;
            }
        }
        return false;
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
            // One Claude tool result can hold a whole picture. It is read only to follow the chain.
            $codex = $this->editor->client === AgentClient::Codex;
            $limit = $codex ? self::CODEX_LIMIT : 8 * self::LINE_LIMIT;
            $line = fgets($this->stream, $limit + 1);
            if ($line === false || !str_ends_with($line, "\n")) {
                if ($line !== false && strlen($line) >= $limit) {
                    throw new RuntimeException('Client event too large.');
                }
                break;
            }
            if ($codex && strlen($line) > self::LINE_LIMIT) {
                if (!self::largeCompaction($line)) throw new RuntimeException('Client event too large.');
                $this->position += strlen($line);
                continue;
            }
            $entry = json_decode($line, true, 64, JSON_THROW_ON_ERROR);
            if ($turn->yields($entry)) {
                break;
            }
            $this->position += strlen($line);
            $turn->append($entry);
        }
    }
}
