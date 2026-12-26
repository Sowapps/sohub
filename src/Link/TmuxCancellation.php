<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

use Closure;

/** Only the local, pinned terminal adapter maps cancel to a key. */
final readonly class TmuxCancellation implements CancelTarget
{
    public function __construct(private HostSession $session, private NativeTranscript $log,
        private Closure $stopping) {}

    public function supportsAutomatic(): bool
    {
        return $this->log->editor->client === AgentClient::Claude;
    }

    private function current(): bool
    {
        $this->log->verify();
        return !($this->stopping)() && $this->session->active()
            && $this->session->binding === $this->log->editor->target && $this->log->editor->current();
    }

    /** The hint classifier alone grants nothing. Require the complete, live native question. */
    public static function dismissible(AgentClient $client, string $frame, int $x, int $y): bool
    {
        if ($client !== AgentClient::Claude || $x !== 2 || $y < 3
            || Activity::classify($client, $frame, $x, $y, false, false) !== 'question') return false;
        $rows = explode("\n", rtrim($frame, "\n"));
        $plain = preg_replace('/\x1b\[[0-9;:]*m/', '', $rows);
        $bottom = count($rows) - 1;
        if ($bottom <= $y + 1 || $bottom - $y > 24 || !preg_match('/^─{20,}$/uD', $plain[$bottom])
            || !preg_match('/^  Enter to select · Esc to cancel$/uD', $plain[$bottom-1])
            || !preg_match('/\x1b\[[0-9;:]*m❯ [1-9]\. /u', $rows[$y])) return false;
        $top = $y - 1;
        while ($top >= 0 && $bottom - $top <= 32 && !preg_match('/^─{20,}$/uD', $plain[$top])) --$top;
        if ($top < 0 || $bottom - $top > 32 || $plain[$top] !== $plain[$bottom]) return false;
        $widget = implode("\n", array_slice($plain, $top+1, $bottom-$top-2));
        if (preg_match('/sohub|\b(?:allow|approve|approval|permission|proceed|trust|execute|command|confirm|yes|no)\b/iu', $widget)) {
            return false;
        }
        return preg_match('/^  Submit\n/', $widget) && preg_match('/^    [1-9]\. Type something$/mD', $widget);
    }

    private function observe(?array &$position = null): ?string
    {
        $editor = $this->log->editor;
        if (!$this->supportsAutomatic() || !$this->current() || !($sample = $editor->frame($columns))
            || !self::dismissible($editor->client, ...$sample)) return null;
        $position = [$sample[1], $sample[2], $columns];
        return hash('sha256', implode('|', $position)."\n".$sample[0]);
    }

    public function widget(): ?string
    {
        return $this->observe();
    }

    public function emptyEditor(): bool
    {
        return $this->current() && $this->log->editor->matches() && $this->current();
    }

    public function cancel(?string $widget, int $until): string
    {
        if ($widget !== null) usleep(80_000);
        $before = $this->observe($position);
        if (($widget !== null && $widget !== $before) || !$this->current() || hrtime(true) >= $until) return 'failed';
        $sent = $this->log->editor->cancel($widget === null ? null : $position, $until);
        if ($sent !== true) return $sent === false ? 'failed' : 'unknown';
        if ($before !== null) {
            usleep(120_000);
            if ($this->emptyEditor()) return 'dismissed';
        }
        return 'sent';
    }
}
