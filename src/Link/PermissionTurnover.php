<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;


/** A second call to the same MCP tool can have exactly the same visible prompt.
 * Require an isolated call, its own result, then a different call ID. Treat
 * omissions, overlapping calls and unfamiliar native formats as inconclusive.
 */
final readonly class PermissionTurnover
{
    private function __construct(private string $id, private string $name, private string $server) {}

    public static function confirmed(AgentClient $client, string $thread, string $turn, string $text, string $before, string $after): bool
    {
        if (!str_ends_with($before, "\n") || !str_ends_with($after, "\n")) return false;
        $first = self::pending($client, $thread, $turn, $before);
        if (!$first || !$first->matches($client, $text)) return false;
        $ended = $next = false;
        foreach (explode("\n", substr($after, 0, -1)) as $line) {
            $event = self::event($client, $thread, json_decode($line, true, 32));
            if ($event === null) continue;
            if (!$ended) {
                if ($event !== $first->id) return false;
                $ended = true;
            } elseif (!$next && $event instanceof self && $event->id !== $first->id
                && $event->server === $first->server && $event->name === $first->name) {
                $next = true;
            } else {
                return false;
            }
        }
        return $next;
    }

    /** Walk back to the verified turn start. A result can close only its own call.
     * Reaching the window edge first leaves the set of simultaneous requests unknown.
     */
    private static function pending(AgentClient $client, string $thread, string $turn, string $before): ?self
    {
        $candidate = null;
        $closed = [];
        foreach (array_reverse(explode("\n", substr($before, 0, -1))) as $line) {
            $row = json_decode($line, true, 32);
            if (!is_array($row)) return null;
            $kind = $row['type'] ?? null;
            if ($client === AgentClient::Codex) {
                if ($kind === 'event_msg' && ($row['payload']['type'] ?? null) === 'task_started') {
                    return !$closed && ($row['payload']['turn_id'] ?? null) === $turn ? $candidate : null;
                }
                if (in_array($kind, ['turn_context','world_state'], true) || ($kind === 'response_item'
                    && in_array($row['payload']['type'] ?? null, ['message','reasoning'], true))) continue;
                if ($kind === 'event_msg' && in_array($row['payload']['type'] ?? null, ['user_message','thread_settings_applied'], true)) continue;
            } elseif ($kind === 'user' && ($row['uuid'] ?? null) === $turn && ($row['sessionId'] ?? null) === $thread) {
                return !$closed ? $candidate : null;
            }
            $event = self::event($client, $thread, $row);
            if ($event === null) continue;
            if ($event === false) return null;
            if (is_string($event)) {
                if (!$candidate || $candidate->id === $event || isset($closed[$event])) return null;
                $closed[$event] = true;
            } elseif (isset($closed[$event->id])) {
                unset($closed[$event->id]);
            } elseif ($candidate) {
                return null;
            } else {
                $candidate = $event;
            }
        }
        return null;
    }

    private function matches(AgentClient $client, string $text): bool
    {
        if ($client === AgentClient::Codex) {
            $title = 'Allow the '.$this->server.' MCP server to run tool "'.$this->name.'"?';
            return str_starts_with(preg_replace('/\s+/', ' ', $text), $title);
        }
        $title = $this->server.' — '.ucwords(str_replace('_', ' ', $this->name)).' Tool:';
        return str_starts_with(preg_replace('/\s+/', ' ', $text), 'Tool use '.$title);
    }

    /** Request, corresponding result ID, irrelevant metadata (null) or barrier (false). */
    private static function event(AgentClient $client, string $thread, mixed $entry): self|string|null|false
    {
        $kind = $entry['type'] ?? null;
        if ($client === AgentClient::Codex) {
            $data = $entry['payload'] ?? [];
            $type = $data['type'] ?? null;
            if ($kind === 'event_msg' && in_array($type, ['item_completed','token_count','item_started'], true)) return null;
            if ($kind !== 'response_item') return false;
            $id = $data['call_id'] ?? null;
            $result = $type === 'function_call_output';
            $server = $data['namespace'] ?? '';
            $name = $data['name'] ?? '';
            if (!$result && ($type !== 'function_call' || !is_string($server) || !str_starts_with($server, 'mcp__'))) return false;
            if (!$result) $server = substr($server, 5);
        } else {
            if (in_array($kind, ['last-prompt','custom-title','agent-name','mode','permission-mode',
                'atis-latch','api-request-route','api-request','tools-used','declined-call'], true)) return null;
            $items = $entry['message']['content'] ?? null;
            if (($entry['sessionId'] ?? null) !== $thread || ($entry['isSidechain'] ?? false)
                || !is_array($items) || count($items) !== 1) return false;
            $data = $items[0] ?? [];
            $result = $kind === 'user' && ($data['type'] ?? null) === 'tool_result';
            $id = $result ? ($data['tool_use_id'] ?? null) : ($data['id'] ?? null);
            if (!$result) {
                if ($kind !== 'assistant' || ($data['type'] ?? null) !== 'tool_use'
                    || !is_string($tool = $data['name'] ?? null) || !str_starts_with($tool, 'mcp__')) return false;
                [, $server, $name] = explode('__', $tool, 3) + [2=>''];
            }
        }
        if (!is_string($id) || $id === '') return false;
        if ($result) return $id;
        if (!is_string($name) || $name === '' || $server === '') return false;
        return new self($id, $name, $server);
    }
}
