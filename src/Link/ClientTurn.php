<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

use Sowapps\SoHub\Protocol\Contract;
use Symfony\Component\Uid\Uuid;
use UnexpectedValueException;

// Correlate one newly appended user turn. Never export the transcript or
// accept a tool result, reasoning, progress update or screen as an answer.
final class ClientTurn
{
    private ?string $turn = null;
    /** @var array<string,true> */
    private array $records = [];
    private bool $received = false;
    private ?string $answer = null;
    private bool $superseded = false;
    private bool $closed = false;
    private bool $merged = false;
    // Claude guidance joins a turn already running, or starts the next one if that turn ends first.
    private bool $joined;
    private bool $taken = false;
    private bool $worked = false;
    private ?string $base;

    public function superseded(): bool
    {
        return $this->superseded;
    }

    /** A local input joined this acknowledged Codex turn. Its answer stays private. */
    public function requiresFollowUp(): bool
    {
        return $this->client === AgentClient::Codex && $this->received && $this->superseded && !$this->complete();
    }

    private ?string $candidate = null;

    public function __construct(
        public readonly string $message,
        private readonly AgentClient $client,
        private readonly string $thread,
        public readonly string $literal,
        ?string $running = null,
        private ?string $after = null,
    ) {
        $this->turn = $running;
        $this->base = $running;
        $this->joined = $running !== null && $client === AgentClient::Claude;
    }

    /** An answer or a tool followed this input. Its end must then come from the client's own records. */
    public function worked(): bool
    {
        return $this->worked;
    }

    /** The client had recorded this input before someone took it back. */
    public function taken(): bool
    {
        return $this->taken;
    }

    /** The turn stopped without an answer for this input. Never attribute a later one to it. */
    public function abandon(): void
    {
        $this->superseded = $this->closed = true;
    }

    /** A later phone message joined this same Claude turn and receives the single final answer. */
    public function merged(): bool
    {
        return $this->merged;
    }

    /** Checked before a record is consumed, so that the later message still reads its own receipt. */
    public function yields(array $entry): bool
    {
        $note = $entry['attachment'] ?? [];
        $type = $entry['type'] ?? null;
        $prompt = $type === 'attachment' && ($note['type'] ?? null) === 'queued_command' && ($note['commandMode'] ?? null) === 'prompt'
            ? $note['prompt'] ?? null : null;
        // Before its first answer, and while it compacts its context, the client writes the later message as an ordinary input.
        if ($type === 'user' && !($entry['isMeta'] ?? false) && !($entry['isCompactSummary'] ?? false)
            && !($entry['isSidechain'] ?? false)) $prompt = $entry['message']['content'] ?? null;
        if ($this->client !== AgentClient::Claude || !$this->received || $this->complete() || !is_string($prompt)
            || ($entry['sessionId'] ?? null) !== $this->thread || $prompt === $this->literal
            || !preg_match("~^(?:\x3a ')?\\[SoHub ~", $prompt)) {
            return false;
        }
        if ($type === 'user' && $this->candidate !== null) {
            // The earlier answer was complete, only its end of turn is missing. It keeps its own answer.
            $this->finish($this->candidate);
            return true;
        }
        return $this->merged = $this->closed = true;
    }

    public function waitingAfter(string $turn): bool
    {
        // A local contribution closes the previous phone audience. An
        // independent queued input can still follow that exact private turn.
        return $this->after === $turn || ($this->superseded && !$this->closed && $this->turn === $turn);
    }

    public function complete(): bool
    {
        return $this->closed || $this->answer !== null;
    }

    public function acceptsGuidance(string $turn): bool
    {
        return !$this->superseded && ($this->client === AgentClient::Claude ? $this->base : $this->turn) === $turn
            && $this->received && $this->answer === null;
    }

    public function received(): bool
    {
        return $this->received;
    }

    public function answer(): ?string
    {
        return $this->answer;
    }

    public function append(array $entry): void
    {
        if ($this->complete()) {
            return;
        }
        if ($this->client === AgentClient::Claude) {
            $this->claude($entry);
            return;
        }
        if (($entry['type'] ?? null) !== 'event_msg') {
            return;
        }
        $event = $entry['payload'];
        $type = $event['type'];
        if (array_key_exists('thread_id', $event) && $event['thread_id'] !== $this->thread) {
            throw new UnexpectedValueException('Conflicting conversation.');
        }
        // An abort naming exactly the received root settles this input alone, without any answer.
        // Every other abort stays ambiguous and is refused below.
        if ($this->received && in_array($type, ['turn_aborted', 'task_aborted'], true)
            && ($event['turn_id'] ?? null) === $this->turn && ($event['root_turn_id'] ?? null) === $this->turn) {
            $this->abandon();
            return;
        }
        // A follow-up can have been queued during an unrelated local task.
        // Consume its terminal boundary without ever relaying that task's answer.
        if ($this->after !== null || $this->superseded) {
            $root = $this->after ?? $this->turn;
            if (in_array($type, ['task_complete', 'turn_aborted', 'task_aborted'], true)
                && ($event['turn_id'] ?? null) === $root
                && ($event['root_turn_id'] ?? null) === $root) {
                $this->after = null;
                $this->closed = $this->superseded;
            } elseif (in_array($type, ['task_started', 'task_complete', 'turn_aborted', 'task_aborted'], true)) {
                throw new UnexpectedValueException('Unexpected turn boundary.');
            }
            return;
        }
        if ($type === 'task_started') {
            $id = $event['turn_id'] ?? '';
            if ($this->turn !== null || !Uuid::isValid($id) || ($event['root_turn_id'] ?? null) !== $id) {
                throw new UnexpectedValueException('Conflicting turn.');
            }
            $this->turn = $id;
        } elseif ($type === 'item_completed' && ($event['item']['type'] ?? null) === 'UserMessage') {
            $content = $event['item']['content'] ?? [];
            // Local input on the acknowledged root changes the audience of the final answer.
            if ($this->received && ($event['turn_id'] ?? null) === $this->turn
                && ($event['root_turn_id'] ?? $this->turn) === $this->turn
                && ($event['thread_id'] ?? null) === $this->thread && $content
                && $content !== [['type'=>'text','text'=>$this->literal]]) {
                $this->superseded = true;
                return;
            }
            if (!$this->turn || $this->received || ($event['turn_id'] ?? null) !== $this->turn
                || (array_key_exists('root_turn_id', $event) && $event['root_turn_id'] !== $this->turn)
                || ($event['thread_id'] ?? null) !== $this->thread || count($content) !== 1
                || ($content[0]['type'] ?? null) !== 'text' || ($content[0]['text'] ?? null) !== $this->literal) {
                throw new UnexpectedValueException('Unrelated user input.');
            }
            $this->received = true;
        } elseif ($type === 'task_complete') {
            if (!$this->received || ($event['turn_id'] ?? null) !== $this->turn
                || ($event['root_turn_id'] ?? null) !== $this->turn) {
                throw new UnexpectedValueException('Unrelated completion.');
            }
            $this->finish($event['last_agent_message'] ?? '');
        } elseif (in_array($type, ['turn_aborted', 'task_aborted'], true)) {
            throw new UnexpectedValueException('Interrupted turn.');
        }
    }

    // Other records are interleaved with a running turn, so the parent chain cannot be required here.
    // The exact text, this conversation and the native end of turn still are.
    private function join(array $entry): bool
    {
        $type = $entry['type'] ?? null;
        if (($entry['sessionId'] ?? null) !== $this->thread || ($entry['isSidechain'] ?? false)) {
            return true;
        }
        $message = $entry['message'] ?? [];
        $body = $message['content'] ?? null;
        $queued = $type === 'attachment' && ($entry['attachment']['type'] ?? null) === 'queued_command'
            && ($entry['attachment']['commandMode'] ?? null) === 'prompt' ? $entry['attachment']['prompt'] ?? null : null;
        // A compaction summary is written by the client, not typed by anyone.
        $prompt = $type === 'user' && is_string($body) && !($entry['isMeta'] ?? false) && !($entry['isCompactSummary'] ?? false);
        if (!$this->received && $type === 'queue-operation' && ($entry['operation'] ?? null) === 'popAll'
            && str_contains((string) ($entry['content'] ?? ''), $this->literal)) {
            $this->taken = true;
            $this->abandon();
            return true;
        }
        if ($this->received && self::interruption($entry)) {
            $this->abandon();
            return true;
        }
        if (!$this->received) {
            if ($queued === $this->literal && Uuid::isValid($entry['uuid'] ?? '')) {
                $this->received = true;
            } elseif ($prompt && $body === $this->literal) {
                // The previous turn ended first. This input owns the next one, with its ordinary chain.
                $this->joined = false;
                return false;
            } elseif ($prompt) {
                // Taken back or replaced on the computer. Never attribute another answer to it.
                $this->superseded = $this->closed = true;
            }
            return true;
        }
        if ($queued !== null || $prompt) {
            // A later local or phone input now shares this final answer.
            $this->superseded = true;
        } elseif ($type === 'user') {
            $this->worked = true;
            $this->candidate = null;
        } elseif ($type === 'assistant') {
            $this->worked = true;
            $this->candidate = $this->final($entry);
        } elseif ($type === 'system' && ($entry['subtype'] ?? null) === 'turn_duration') {
            if ($this->superseded) {
                $this->closed = true;
            } else {
                $this->finish($this->candidate ?? '');
            }
        }
        return true;
    }

    /** Claude writes no end of turn after Escape, only this line in place of the next input. */
    public static function interruption(array $entry): bool
    {
        $body = $entry['message']['content'] ?? null;
        return ($entry['type'] ?? null) === 'user' && is_array($body) && count($body) === 1
            && str_starts_with((string) ($body[0]['text'] ?? ''), '[Request interrupted by user');
    }

    private function final(array $entry): ?string
    {
        $message = $entry['message'] ?? [];
        $body = $message['content'] ?? null;
        if (($message['role'] ?? null) !== 'assistant' || ($message['stop_reason'] ?? null) !== 'end_turn'
            || ($entry['isApiErrorMessage'] ?? false) || !is_array($body)) {
            return null;
        }
        return implode("\n", array_column(array_filter($body, static fn ($block) => ($block['type'] ?? null) === 'text'), 'text'));
    }

    private function claude(array $entry): void
    {
        if ($this->joined && $this->join($entry)) {
            return;
        }
        if ($this->received && ($entry['sessionId'] ?? null) === $this->thread && self::interruption($entry)) {
            $this->abandon();
            return;
        }
        $type = $entry['type'] ?? null;
        if (!in_array($type, ['user', 'assistant', 'attachment', 'system'], true)) {
            return;
        }
        if (($entry['sessionId'] ?? null) !== $this->thread || ($entry['isSidechain'] ?? false)
            || !Uuid::isValid($entry['uuid'] ?? '')) {
            throw new UnexpectedValueException('Unrelated client record.');
        }
        $message = $entry['message'] ?? [];
        $body = $message['content'] ?? null;
        if (!$this->received) {
            if ($type !== 'user' || ($message['role'] ?? null) !== 'user'
                || $body !== $this->literal || ($entry['isMeta'] ?? false)) {
                throw new UnexpectedValueException('Unrelated input.');
            }
            $this->received = true;
            $this->base = $entry['uuid'];
            $this->records = [];
        } else {
            // Results of tools run together each follow their own call, not the last record. Any record of this
            // turn is a valid parent. Another branch never is.
            $boundary = $type === 'system' && ($entry['subtype'] ?? null) === 'compact_boundary';
            if (!isset($this->records[$entry[$boundary ? 'logicalParentUuid' : 'parentUuid'] ?? ''])) {
                throw new UnexpectedValueException('Broken client event chain.');
            }
            if ($type === 'user' && ($entry['isCompactSummary'] ?? false)) {
                // Written by the client when it compacts its context inside this turn.
                $this->candidate = null;
            } elseif ($type === 'user') {
                if (!is_array($body) || !$body) {
                    throw new UnexpectedValueException('Concurrent turn.');
                }
                $this->worked = true;
                foreach ($body as $block) {
                    if (($block['type'] ?? null) !== 'tool_result') {
                        throw new UnexpectedValueException('Concurrent input.');
                    }
                }
                $this->candidate = null;
            } elseif ($type === 'assistant') {
                $this->worked = true;
                $this->candidate = null;
                if (($message['role'] ?? null) === 'assistant' && ($message['stop_reason'] ?? null) === 'end_turn'
                    && !($entry['isApiErrorMessage'] ?? false) && is_array($body)) {
                    $text = [];
                    foreach ($body as $block) {
                        if (($block['type'] ?? null) === 'text') {
                            $text[] = $block['text'];
                        }
                    }
                    $this->candidate = implode("\n", $text);
                }
            } elseif ($type === 'system' && ($entry['subtype'] ?? null) === 'turn_duration') {
                if ($this->superseded) $this->closed = true;
                else $this->finish($this->candidate ?? '');
            } elseif ($type === 'attachment' && ($entry['attachment']['type'] ?? null) === 'queued_command'
                && ($entry['attachment']['commandMode'] ?? null) === 'prompt') {
                // Somebody typed at the terminal during this turn. The answer is no longer for the phone alone.
                $this->superseded = true;
            }
        }
        $this->turn = $entry['uuid'];
        $this->records[$entry['uuid']] = true;
    }

    private function finish(mixed $text): void
    {
        if (!is_string($text)) {
            $this->abandon();
            return;
        }
        try {
            Contract::text($text);
        } catch (\Sowapps\SoHub\Protocol\Fault) {
            // No partial answer or later text may be attached to this delivery.
            $this->abandon();
            return;
        }
        $this->answer = $text;
    }
}
