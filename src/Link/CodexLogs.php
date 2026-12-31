<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

use Symfony\Component\Uid\Uuid;

// A direct Codex process can also own its delegated agents' transcripts.
// Only the pinned root is a source. Never follow a child or read its conversation.
final class CodexLogs
{
    /** @param list<string> $logs */
    public static function matches(string $root, string $thread, array $logs): bool
    {
        return self::observe($root, $thread, $logs) === true;
    }

    /** A child may open its rollout just before writing the first record. */
    public static function observe(string $root, string $thread, array $logs): ?bool
    {
        if (!in_array($root, $logs, true) || !str_ends_with($root, '-'.$thread.'.jsonl')) {
            return false;
        }
        $complete = true;
        foreach ($logs as $path) {
            if ($path === $root) continue;
            $id = substr($path, -42, 36);
            if ($id === $thread || !Uuid::isValid($id) || !str_ends_with($path, '-'.$id.'.jsonl')
                || !is_file($path) || realpath($path) !== $path || @fileowner($path) !== @fileowner($root)) {
                return false;
            }
            $handle = @fopen($path, 'rb');
            if (!$handle) return false;
            try {
                $line = fgets($handle, 1048577);
                if (!$line || !str_ends_with($line, "\n")) {
                    if (strlen((string)$line) >= 1048576) return false;
                    // Still check the remaining files. A known mismatch wins.
                    $complete = false;
                    continue;
                }
                $row = json_decode($line, true, 32);
                $meta = $row['payload'] ?? null;
                $spawn = $meta['source']['subagent']['thread_spawn'] ?? null;
                if (($row['type'] ?? null) !== 'session_meta' || ($meta['id'] ?? null) !== $id
                    || ($spawn['depth'] ?? null) !== 1 || ($spawn['parent_thread_id'] ?? null) !== $thread) {
                    return false;
                }
            } finally { fclose($handle); }
        }
        return $complete ? true : null;
    }
}
