<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

enum AgentClient: string
{
    case Codex = 'codex';
    case Claude = 'claude';

    private const int LINE_LIMIT = 1024;
    public const int BODY_LIMIT = self::LINE_LIMIT - 45; // "[SoHub " + UUID + "] "

    public function cancelKey(): string
    {
        return match ($this) {
            self::Codex, self::Claude => 'Escape',
        };
    }

    // Only single-line terminal data. Preserve multiline text as a JSON string
    // so even a disabled bracketed paste mode cannot interpret a newline as Enter.
    public function literal(SubmissionRequest $request): ?string
    {
        $text = $request->text;
        // Plain punctuation and questions are chat, quoted behind the message reference.
        // Command-like input with a payload goes through a private file instead.
        $punctuation = preg_match('/\A[\s\p{Z}]*(?:[!?][\s\p{Z}!?]*\z|\?)/u', $text);
        if ((!$punctuation && preg_match('/^[\s\p{Z}]*[!\/#@]/u', $text))
            || preg_match('/[\p{Cf}\p{Zl}\p{Zp}]/u', $text)) {
            return null;
        }
        if ($punctuation || trim($text) !== $text || strpbrk($text, "\t\n") !== false) {
            $text = json_encode($text, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }
        return self::context('[SoHub '.$request->message.'] '.$text, $request);
    }

    public static function context(string $line, SubmissionRequest $request, bool $bash = false): ?string
    {
        if ($request->dictation) {
            $origin = $request->dictation === 'mixed' ? ' [Dictated and edited]' : ' [Dictated]';
            $line = $bash ? substr($line,0,-1).$origin."'" : $line.$origin;
        }
        if ($request->parent) {
            $reference = ' [Reply to '.$request->parent;
            $end = ']'.($bash ? "'" : '');
            $line = ($bash ? substr($line, 0, -1) : $line).$reference;
            if ($request->excerpt) {
                $quote = ' · quoted text '.json_encode($request->excerpt, JSON_HEX_APOS | JSON_UNESCAPED_UNICODE
                    | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                if (strlen($line.$quote.$end) <= self::LINE_LIMIT) {
                    $line .= $quote;
                }
            }
            $line .= $end;
        }
        return strlen($line) <= self::LINE_LIMIT ? $line : null;
    }

    // Claude can print the session name inside the upper rule. The plain
    // lower rule gives the width, so prose or a partial line never qualifies.
    public static function opens(string $row, string $below): bool
    {
        return preg_match('/^─{20,}$/uD', $row) || (preg_match('/^─{20,}$/uD', $below)
            && preg_match('/^─+ \S(?:.*\S)? ─+$/uD', $row) && mb_strwidth($row) === mb_strwidth($below));
    }

    /**
     * Claude suggests a next message in dim text inside its empty editor. Typed text is never dim, and the cursor
     * stays before the suggestion, which vanishes at the first key. Return the frame as the empty editor it is.
     */
    public function unsuggested(string $screen, int $x, int $y): string
    {
        if ($this !== self::Claude || $x !== 2) return $screen;
        $rows = explode("\n", $screen);
        $live = implode("\n", array_slice($rows, $y));
        $dim = '\x1b\[(?:0;)?2m[^\x1b\n]*';
        // A terminal with focus paints the cursor over the first letter. A long suggestion wraps under itself.
        if (!preg_match('/^((?:\x1b\[[0-9;]*m)*❯\x{00a0})(?:\x1b\[(?:2;)?7m[^\x1b\n](?:\x1b\[0m)?)?'.$dim
            .'(?:(?:\x1b\[0m)?\n  (?:'.$dim.'|[^\x1b\n]+))*\x1b\[0m(?=\n)/u', $live, $found)
            || str_contains($found[0], 'queued messages')) return $screen;
        $rest = substr($live, strlen($found[0]));
        return implode("\n", [...array_slice($rows, 0, $y), $found[1].$rest]);
    }

    /**
     * The text someone typed in Claude's editor and has not sent, or null when there is none or when the screen is
     * not certain. Claude can put this text aside and restores it by itself after the next submission.
     */
    public function draft(string $screen, int $x, int $y): ?string
    {
        if ($this !== self::Claude) return null;
        $raw = explode("\n", $this->unsuggested($screen, $x, $y));
        $rows = preg_replace('/\x1b\[[0-9;:]*m/', '', $raw);
        $rule = static fn (string $row): bool => (bool) preg_match('/^─{20,}$/uD', $row);
        for ($end = $y + 1; isset($rows[$end]) && !$rule($rows[$end]); ++$end) {
            if (!str_starts_with($rows[$end], '  ')) return null;
        }
        if (!isset($rows[$end])) return null;
        for ($top = $y; $top > 0 && !self::opens($rows[$top - 1], $rows[$end]); --$top) {
            if (!str_starts_with($rows[$top], '  ')) return null;
        }
        if ($top === 0 || !str_starts_with($rows[$top], "❯\u{00a0}")) return null;
        $text = rtrim(implode("\n", array_slice($rows, $top, $end - $top)));
        // Dim text is a hint of the client. An earlier text already put aside would be lost by a second one.
        if (rtrim($text, "\u{00a0} ") === '❯' || preg_match('/❯\x{00a0}(?:\x1b\[7m.\x1b\[0m)?\x1b\[(?:0;)?2m/u', $raw[$top])
            || str_contains(implode("\n", array_slice($rows, max(0, $top - 3), 2)), 'draft stashed')) return null;
        return $text;
    }

    /** Read a single fully visible input row. Wrapping can hide word boundaries or an earlier line. */
    public function visibleInput(string $screen, int $x, int $y, int $columns): ?string
    {
        if ($y<1 || $x<=2 || $x>=$columns-1) return null;
        $rows = explode("\n", $screen);
        $raw = $rows[$y] ?? '';
        if (str_contains($raw, "\033[2m") || str_contains($screen, 'draft stashed')) return null;
        $line = preg_replace('/\x1b\[[0-9;:]*m/', '', $raw);
        $prefix = $this===self::Codex ? '› ' : "❯\u{00a0}";
        if (!str_starts_with($line,$prefix)) return null;
        if ($this===self::Claude && preg_match('/\x1b\[7m(?:\x1b\[[0-9;:]*m)* \x1b\[0m$/D',$raw)) {
            $line = substr($line,0,-1);
        }
        // Unfocused terminals may drop typed spaces. Only use the native cursor at the end.
        $text = substr($line,strlen($prefix)).str_repeat(' ',max(0,$x-mb_strwidth($line)));
        if ($text==='' || strlen($text)>4096 || preg_match('/[\p{Cc}\p{Cf}]|^\s*(?:\[SoHub|\[Pasted|[!\/])/u',$text)
            || !$this->matches($screen,$x,$y,$text,false,[],null,$columns)) return null;
        return $text;
    }

    // Read only the live editor between its rules. Ignore historic prompts.
    public function matches(string $screen, int $x, int $y, ?string $expected, bool $guiding = false,
        array $queue = [], ?string $guidance = null, ?int $columns = null): bool
    {
        if ($expected === null && !$guiding) $screen = $this->unsuggested($screen, $x, $y);
        $raw = explode("\n", $screen);
        $rows = preg_replace('/\x1b\[[0-9;:]*m/', '', $raw);
        $rule = static fn ($row) => preg_match('/^─{20,}$/uD', $row);
        if (!isset($rows[$y], $rows[$y + 1])) {
            return false;
        }
        // Codex reserves the last column and draws a blank cursor line on
        // exact fit. Never classify that line alone as an empty editor.
        $wrap = $this === self::Codex && $expected !== null && $columns >= 40 && $x === 2
            && $y > 0 && $rows[$y] === '' && mb_strwidth($rows[$y-1]) === $columns-1;
        $last = $wrap ? $y-1 : $y;
        $top = $last;
        if ($rule($rows[$y + 1])) {
            $opens = $this === self::Claude ? static fn ($row) => self::opens($row, $rows[$y + 1]) : $rule;
            while ($top > 0 && !$opens($rows[$top - 1])) {
                --$top;
            }
        } elseif ($this === self::Codex && $rows[$y + 1] === '') {
            // With a known terminal palette Codex paints a band instead of rules.
            // Match both the painted padding and the cursor row, never a historic prompt.
            while ($top > 0 && str_starts_with($rows[$top], '  ')) {
                --$top;
            }
            if ($top === 0 || $rows[$top - 1] !== '' || !str_starts_with($raw[$top], "\033[1m›")
                || !preg_match('/\x1b\[48;2;\d{1,3};\d{1,3};\d{1,3}m/', $raw[$top - 1], $paint)
                || !str_contains($raw[$top], $paint[0]) || !str_contains($raw[$y + 2] ?? '', "\033[49m")) {
                return false;
            }
        } else {
            return false;
        }
        $boundary = $top;
        if ($this === self::Codex) {
            $boundary = $guidance === null ? CodexQueue::boundary($rows, $top - 1, $queue)
                : CodexQueue::guideBoundary($rows, $top - 1, $guidance);
        }
        if ($boundary === null) {
            return false;
        }
        $tail = implode("\n", array_slice($rows, max(0, $boundary - 5), min(5, $boundary)))
            ."\n".implode("\n", array_slice($rows, $y + 1));
        if ($guiding) {
            // Claude takes the same Enter during work. Its own queue record then proves receipt.
            // Its footer drops the hint while text is present. The caller then rechecks the running
            // turn in the transcript before every paste and before Enter.
            if ((!str_contains($tail, 'esc to interrupt') && ($this === self::Codex || $expected === null))
                || ($this === self::Codex && (str_contains($tail, 'Messages to be submitted')
                    || ($expected !== null && !str_contains($tail, 'tab to queue message'))))) {
                return false;
            }
            $tail = str_replace('esc to interrupt', '', $tail);
        }
        $prefix = $this === self::Codex ? '› ' : "❯\u{00a0}";
        if ($top === 0 || !str_starts_with($rows[$top], $prefix)
            || preg_match('/esc (?:to |· )?(?:interrupt|cancel|stop)|approve|allow once|permission required|confirm with|queued messages/i', $tail)) {
            return false;
        }
        if ($this === self::Claude) {
            // The inverted space is the Claude cursor. Never trim typed spaces.
            // A terminal without focus draws none. Only the exact native cursor
            // position, checked below, then proves the end of the editor.
            if (preg_match('/\x1b\[7m(?:\x1b\[[0-9;:]*m)* \x1b\[0m$/D', $raw[$y])) {
                $rows[$y] = substr($rows[$y], 0, -1);
            } elseif (str_contains($raw[$y], "\033[7m") || $x < mb_strwidth($rows[$y])) {
                return false;
            } else {
                // tmux drops the blanks at the end of a row. The cursor alone still shows the spaces typed there.
                $rows[$y] .= str_repeat(' ', $x - mb_strwidth($rows[$y]));
            }
            if ($expected === null) {
                return $top === $y && $x === 2 && $rows[$y] === $prefix;
            }
        }
        if ($expected === null) {
            return $top === $y && $x === 2 && $rows[$y] === '› Ask Codex to do anything'
                && str_contains($raw[$y], "\033[2mAsk Codex");
        }
        // Both editors visually wrap words, suppressing the inter-word space.
        for ($i = $top; $i <= $last; ++$i) {
            if ($i > $top && !str_starts_with($rows[$i], '  ')) {
                return false;
            }
            $part = mb_substr($rows[$i], 2);
            // A space beyond the edge of a full row only leaves the cursor on the next, empty row.
            if ($part === '' && $i === $last && $i > $top && $expected === '') break;
            if ($part === '' || !str_starts_with($expected, $part)) {
                return false;
            }
            $expected = substr($expected, strlen($part));
            if ($i < $last && str_starts_with($expected, ' ')) {
                $expected = ltrim($expected, ' ');
            }
        }
        return $expected === '' && ($wrap || $x === mb_strwidth($rows[$y]));
    }
}
