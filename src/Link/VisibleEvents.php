<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

use Sowapps\SoHub\Protocol\{Contract, Fault};
use Symfony\Component\Uid\Uuid;

/** Extract only visible, single-thread dialogue. Never infer authorship from the screen. */
final class VisibleEvents
{
    private ?string $turn = null;
    /** @var array<string,true> Records of the current Claude turn. Tools run together give several branches. */
    private array $turnRecords = [];
    private bool $local = false;
    private bool $remote = false;
    private bool $mixed = false;
    private bool $peerSeen = false;
    private int $inputs = 0;
    public bool $relayed = false;
    public bool $gap = false;

    public function __construct(private readonly AgentClient $client, private readonly string $thread) {}

    public function incompleteAudience(): void
    {
        // Lost history could contain a private notice. A fresh ordinary input can
        // still establish a visible turn, a system background completion cannot.
        $this->peerSeen = true;
        $this->turnRecords = [];
        $this->turn = null;
        $this->local = $this->remote = false;
    }

    /** Inspect only audience markers in skipped Claude records. Do not retain or import their dialogue. */
    public static function privateNotice(array $entry): bool
    {
        foreach ([$entry['message']['content'] ?? null, $entry['attachment']['prompt'] ?? null] as $body) {
            if (is_string($body) && self::peer($body)) return true;
        }
        return false;
    }

    private static function peer(string $text): bool
    {
        return preg_match("~^(?:\x3a ')?\\[SoHub peer notice\\] ~D", $text) === 1;
    }

    public function append(array $entry, int $offset, string $detail): ?array
    {
        $this->relayed = false;
        $item = $this->client === AgentClient::Codex ? $this->codex($entry, $offset) : $this->claude($entry);
        if (!$item) {
            return null;
        }
        [$id, $category, $text] = $item;
        if ($category === 'local' && $detail === 'final' || $category === 'progress' && $detail !== 'progress') {
            return null;
        }
        try {
            Contract::text($text);
        } catch (Fault) {
            $this->gap = true;
            return null;
        }
        return ['id' => (string) Uuid::v5(Uuid::fromString($this->thread), $category.'/'.$id),
            'category' => $category, 'text' => $text];
    }

    private function user(string $id, string $text): ?array
    {
        if (self::peer($text)) {
            // Suppress progress as well as the final, even during later history imports.
            $this->local = $this->remote = false;
            $this->peerSeen = true;
            $this->mixed = $this->relayed = true;
            return null;
        }
        $this->remote = preg_match("~^(?:\x3a ')?\\[SoHub [a-f0-9-]{36}\\] ~D", $text) === 1;
        $this->relayed = $this->remote;
        $this->local = !$this->remote && !preg_match('~^\\s*(?:[!/#]|<[a-zA-Z_-]+[ >]|\\[Request interrupted)~', $text);
        return $this->local ? [$id, 'local', $text] : null;
    }

    private function codex(array $entry, int $offset): ?array
    {
        if (($entry['type'] ?? '') !== 'event_msg') {
            return null;
        }
        $p = $entry['payload'] ?? [];
        $type = $p['type'] ?? '';
        if (($p['thread_id'] ?? $this->thread) !== $this->thread) {
            return null;
        }
        $id = $p['turn_id'] ?? null;
        if ($type === 'task_started') {
            $this->turn = is_string($id) && Uuid::isValid($id) && ($p['root_turn_id'] ?? null) === $id ? $id : null;
            $this->local = $this->remote = $this->mixed = false;
            $this->inputs = 0;
        }
        if (!$this->turn || ($id !== null && $id !== $this->turn)
            || ($p['root_turn_id'] ?? $this->turn) !== $this->turn) {
            return null;
        }
        if ($type === 'item_completed' && ($p['item']['type'] ?? '') === 'UserMessage') {
            // Once local input follows a mobile request in this turn, the feed
            // must not export it or the answer as a separate local exchange.
            if ($this->remote || $this->mixed) {
                $this->local = $this->remote = false;
                $this->mixed = $this->relayed = true;
                return null;
            }
            $parts = $p['item']['content'] ?? [];
            if ($id === $this->turn && ($p['thread_id'] ?? '') === $this->thread && is_array($parts)
                && count($parts) === 1 && ($parts[0]['type'] ?? '') === 'text' && is_string($parts[0]['text'] ?? null)) {
                // Preserve IDs for the first input in previously imported turns.
                // Additional local edits have distinct stable transcript positions.
                $entry = $this->user(++$this->inputs === 1 ? $id : $id.'/'.$offset, $parts[0]['text']);
                if ($this->remote && $this->inputs > 1) {
                    $this->mixed = true;
                    $this->remote = false;
                }
                return $entry;
            }
            $this->local = $this->remote = false;
        }
        if ($type === 'agent_message' && ($p['phase'] ?? '') === 'commentary'
            && ($this->local || $this->remote) && is_string($p['message'] ?? null)) {
            return [$this->turn.'/'.$offset, 'progress', $p['message']];
        }
        if ($type === 'task_complete' || $type === 'turn_aborted') {
            $this->relayed = $this->remote;
            $this->turn = null;
            if ($type === 'task_complete' && $this->local && $id && ($p['root_turn_id'] ?? null) === $id
                && is_string($p['last_agent_message'] ?? null)) {
                return [$id, 'final', $p['last_agent_message']];
            }
        }
        return null;
    }

    private function claude(array $entry): ?array
    {
        if (($entry['sessionId'] ?? null) !== $this->thread || ($entry['isSidechain'] ?? true) !== false
            || !is_string($id = $entry['uuid'] ?? null) || !Uuid::isValid($id)) {
            return null;
        }
        $type = $entry['type'] ?? '';
        $message = $entry['message'] ?? [];
        $body = $message['content'] ?? null;
        $note = $entry['attachment'] ?? [];
        $inside = isset($this->turnRecords[$entry['parentUuid'] ?? '']);
        if ($type === 'system' && ($entry['subtype'] ?? '') === 'compact_boundary'
            && isset($this->turnRecords[$entry['logicalParentUuid'] ?? ''])) {
            $inside = true;
        }
        if ($type === 'attachment' && ($note['type'] ?? '') === 'queued_command'
            && is_string($note['prompt'] ?? null)
            && self::peer($note['prompt'])) {
            // A background task can resume during the paste and fold this notice into a local turn.
            $this->local = $this->remote = false;
            $this->peerSeen = true;
            $this->turnRecords = [];
            return null;
        }
        if ($type === 'user' && ($entry['isCompactSummary'] ?? false)) {
            // The client summarized its context and goes on with the same turn. Nobody wrote this text.
            $this->turnRecords = $inside ? $this->turnRecords + [$id => true] : [];
            return null;
        }
        if ($type === 'attachment' && ($note['type'] ?? '') === 'queued_command' && ($note['commandMode'] ?? '') === 'prompt'
            && ($note['origin']['kind'] ?? '') === 'human' && is_string($note['prompt'] ?? null)
            && $inside && !preg_match("~^(?:\x3a ')?\\[SoHub ~", $note['prompt'])) {
            // Typed on the computer during the current turn. The turn itself keeps its audience.
            $this->turnRecords[$id] = true;
            return [$id, 'local', $note['prompt']];
        }
        if ($type === 'user' && ($entry['isMeta'] ?? false) && ($entry['turnCompanion'] ?? false) && $inside) {
            // A note added by the client inside this turn, for example the scale of an image. Same turn, same audience.
            $this->turnRecords[$id] = true;
            return null;
        }
        if ($type === 'user' && is_string($body)) {
            $this->turnRecords = [$id => true];
            $this->local = $this->remote = false;
            if (($entry['isMeta'] ?? false) || ($message['role'] ?? '') !== 'user') {
                return null;
            }
            if (($entry['origin']['kind'] ?? '') === 'task-notification' && ($entry['promptSource'] ?? '') === 'system'
                && str_starts_with($body, '<task-notification>')) {
                // A background completion lacks a trustworthy link to its original audience.
                $this->local = !$this->peerSeen;
                return null;
            }
            return $this->user($id, $body);
        }
        if (!in_array($type, ['user', 'assistant', 'attachment', 'system'], true) || !$this->turnRecords) {
            return null;
        }
        if (!$inside) {
            $this->turnRecords = [];
            return null;
        }
        $this->turnRecords[$id] = true;
        if ($type !== 'assistant' || !is_array($body) || ($message['role'] ?? '') !== 'assistant'
            || ($entry['isApiErrorMessage'] ?? false) || ($entry['isMeta'] ?? false)) {
            return null;
        }
        $final = ($message['stop_reason'] ?? '') === 'end_turn';
        $this->relayed = $this->remote && $final;
        if (!$this->local && !($this->remote && !$final)) {
            return null;
        }
        $text = [];
        foreach ($body as $block) {
            if (($block['type'] ?? '') === 'text' && is_string($block['text'] ?? null)) {
                $text[] = $block['text'];
            }
        }
        return $text ? [$id, $final ? 'final' : 'progress', implode("\n", $text)] : null;
    }
}
