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
    private bool $received = false;
    private ?string $answer = null;

    public function __construct(
        public readonly string $message,
        private readonly AgentClient $client,
        private readonly string $thread,
        private readonly string $literal,
    ) {}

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
        if ($this->answer !== null) {
            return;
        }
        if (($entry['type'] ?? null) !== 'event_msg') {
            return;
        }
        $event = $entry['payload'];
        $type = $event['type'];
        if ($type === 'task_started') {
            $id = $event['turn_id'] ?? '';
            if ($this->turn !== null || !Uuid::isValid($id) || ($event['root_turn_id'] ?? null) !== $id) {
                throw new UnexpectedValueException('Conflicting turn.');
            }
            $this->turn = $id;
        } elseif ($type === 'item_completed' && ($event['item']['type'] ?? null) === 'UserMessage') {
            $content = $event['item']['content'] ?? [];
            if (!$this->turn || $this->received || ($event['turn_id'] ?? null) !== $this->turn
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

    private function finish(string $text): void
    {
        Contract::text($text);
        $this->answer = $text;
    }
}
