<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

// Only the live follow-up list directly above the verified editor is evidence
// of a Tab. A final answer still needs an exact receipt in the native log.
final class CodexQueue
{
    /**
     * A Tab can coincide with a completion. Only remove earlier entries
     * proven by the transcript, with the current root still accounted for.
     * @param list<ClientTurn> $turns
     * @return list<string>|null
     */
    public static function remaining(array $turns, string $root): ?array
    {
        $matched = false;
        $expected = [];
        foreach ($turns as $turn) {
            if (!$matched) {
                if ($turn->complete()) continue;
                if (!$turn->acceptsGuidance($root) && !$turn->waitingAfter($root)) return null;
                $matched = true;
            }
            if (!$turn->received()) $expected[] = $turn->literal;
        }
        return $matched && $expected ? $expected : null;
    }

    /** Match the entire ordered list and return the first row of the list. */
    public static function boundary(array $rows, int $end, array $expected): ?int
    {
        if (trim($rows[$end - 1] ?? '') !== 'shift+← edit last queued message') {
            return $expected ? null : $end;
        }
        if (!$expected) {
            return null;
        }
        $items = [];
        for ($i = $end - 2; $i >= 0; --$i) {
            if ($rows[$i] === '• Queued follow-up inputs') {
                break;
            }
        }
        if ($i < 0) {
            return null;
        }
        for ($j = $i + 1; $j < $end - 1; ++$j) {
            if (str_starts_with($rows[$j], '  ↳ ')) {
                $items[] = [mb_substr($rows[$j], 4)];
            } elseif ($items && str_starts_with($rows[$j], '    ')) {
                $items[count($items)-1][] = substr($rows[$j], 4);
            } else {
                return null;
            }
        }
        if (count($expected) !== count($items)) {
            return null;
        }
        foreach ($expected as $index => $literal) {
            if (!self::preview($items[$index], $literal)) {
                return null;
            }
        }
        return $i;
    }

    /** The guidance heading itself wraps in an 80-column pane. */
    public static function guideBoundary(array $rows, int $end, string $literal): ?int
    {
        $label = '• Messages to be submitted after next tool call (press esc to interrupt and send immediately)';
        for ($i = $end - 1; $i >= 0; --$i) {
            if (str_starts_with($rows[$i], '  ↳ ')) {
                break;
            }
        }
        if ($i < 1) {
            return null;
        }
        $preview = array_map('trim', array_slice($rows, $i, $end - $i));
        if (!self::preview($preview, '↳ '.$literal)) {
            return null;
        }
        $header = '';
        for ($j = $i - 1; $j >= 0 && strlen($header) < strlen($label); --$j) {
            $header = trim(trim($rows[$j]).' '.$header);
            if ($header === $label) {
                return $j;
            }
        }
        return null;
    }

    /** Codex wraps between words or inside a path. Never add a space inside a path. */
    public static function preview(array $rows, string $literal): bool
    {
        $rest = $literal;
        foreach ($rows as $i => $line) {
            // Long entries show three lines and an ellipsis after a verified paste.
            if ($i === 3 && $line === '…' && count($rows) === 4) {
                return $rest !== '' && strlen($literal) - strlen($rest) >= 64;
            }
            if ($i && !str_starts_with($rest, $line)) {
                $rest = ltrim($rest, ' ');
            }
            if ($line === '' || !str_starts_with($rest, $line)) {
                return false;
            }
            $rest = substr($rest, strlen($line));
        }
        return $rest === '';
    }
}
