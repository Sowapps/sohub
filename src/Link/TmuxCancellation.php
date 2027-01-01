<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

use Closure;

/** Only the local, pinned terminal adapter maps cancel to a key. */
final readonly class TmuxCancellation implements CancelTarget, ResumeTarget, ContextTarget
{
    public function __construct(private HostSession $session, private NativeTranscript $log,
        private Closure $stopping) {}

    public function supportsAutomatic(): bool
    {
        return $this->log->editor->client === AgentClient::Claude;
    }

    /** Only the native footer below the cursor may supply a percentage. */
    public static function contextUsed(string $screen, int $cursor): ?int
    {
        $plain = preg_replace('/\x1b\[[0-9;:]*m/', '', $screen);
        $rows = explode("\n", rtrim($plain));
        if (count($rows)-1 <= $cursor) return null;
        $footer = end($rows);
        if (preg_match_all('/(?<![\w.+-])(100|[1-9]?[0-9])% context (used|left)\b/i', $footer, $matches)!==1) return null;
        $value = (int)$matches[1][0];
        return strtolower($matches[2][0])==='left' ? 100-$value : $value;
    }

    public function contextSample(): ?array
    {
        $editor = $this->log->editor;
        if ($editor->client!==AgentClient::Codex) return null;
        try {
            if (!$this->current() || !($frame=$editor->frame($columns))) return null;
            $used = self::contextUsed($frame[0], $frame[2]);
            if ($used===null) return null;
            return ['used'=>$used, 'ready'=>$used>0 && $editor->client->matches(...[...$frame,null,false,[],null,$columns])
                && $this->log->idle()];
        } catch (\Throwable) {
            return null;
        }
    }

    public function compactContext(int $until): string
    {
        if (hrtime(true)>=$until || !($this->contextSample()['ready'] ?? false)) return 'failed';
        $offset = $this->log->size(true);
        $sent = $this->log->editor->compact($this->log,$offset,$until,
            fn () => !($this->stopping)() && $this->session->active());
        if ($sent!==true) return $sent===false ? 'failed' : 'unknown';
        // Never send another key to find out what happened.
        while (hrtime(true)<$until && $this->current()) {
            if ($this->log->compactedSince($offset)) return 'compacted';
            usleep(100_000);
        }
        return 'unknown';
    }

    private function current(): bool
    {
        $this->log->verify();
        return !($this->stopping)() && $this->session->active()
            && $this->session->binding === $this->log->editor->target && $this->log->editor->current();
    }

    public function resumeHistory(int $until): bool
    {
        $editor = $this->log->editor;
        try {
            $this->log->verify();
            if (!$editor->readable() || ($this->stopping)() || !$this->session->active()
                || $this->session->binding !== $editor->target || hrtime(true) >= $until) return false;
        } catch (\Throwable) {
            return false;
        }
        return $editor->resumeHistory($until, allowed: fn () => !($this->stopping)() && $this->session->active());
    }

    /** The hint classifier alone grants nothing. Require the complete, live native question. */
    public static function dismissible(AgentClient $client, string $frame, int $x, int $y): bool
    {
        if ($client !== AgentClient::Claude || $x !== 2 || $y < 3
            || Activity::classify($client, $frame, $x, $y, false, false) !== 'question') return false;
        $rows = explode("\n", rtrim($frame, "\n"));
        $plain = preg_replace('/\x1b\[[0-9;:]*m/', '', $rows);
        $bottom = count($rows) - 1;
        // Only the pinned single-choice layout. Reject unrecognized titles, editor
        // text, activity indicators and extra rows instead of guessing intent.
        if ($y !== 3 || $bottom < 6 || $bottom > 13 || !preg_match('/^─{20,}$/uD', $plain[0])
            || $plain[0] !== $plain[$bottom] || $plain[1] !== '  Submit' || $plain[2] !== '  Choose one'
            || $plain[$bottom-1] !== '  Enter to select · Esc to cancel'
            || $plain[$bottom-2] !== '    '.($bottom-4).'. Type something'
            || !preg_match('/^  \x1b\[7m❯ 1\. [^\x1b]+\x1b\[0m$/uD', $rows[$y])) return false;
        for ($i = $y + 1; $i < $bottom - 2; $i++) {
            if (!str_starts_with($plain[$i], '    '.($i - 2).'. ')) return false;
        }
        $options = implode("\n", array_slice($plain, $y, $bottom-$y-2));
        return !preg_match('/sohub|interrupt|thinking|working|[›❯].*[›❯]|\b(?:allow|approve|approval|permission|proceed|trust|execute|command|confirm|yes|no)\b/iu', $options);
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
        // A permission is never an auto-dismissible widget. Its presence is evidence
        // for the result of an explicit press only, never a condition for that press.
        $permission = false;
        if ($widget === null && $this->current()) {
            try {
                $permission = Activity::sample($this->log) === 'permission';
            } catch (\Throwable) {
                // Unrecognized screens still support manual cancellation.
            }
        }
        if (($widget !== null && $widget !== $before) || !$this->current() || hrtime(true) >= $until) return 'failed';
        $sent = $this->log->editor->cancel($widget === null ? null : $position, $until);
        if ($sent !== true) return $sent === false ? 'failed' : 'unknown';
        if ($before !== null || $permission) {
            // Read only. Never repeat Escape while waiting for the UI to settle.
            try {
                for ($i = 0; $i < 12 && hrtime(true) + 100_000_000 < $until; ++$i) {
                    usleep(100_000);
                    if ($this->emptyEditor() && hrtime(true) < $until) return 'dismissed';
                }
            } catch (\Throwable) {
                // The key was sent but observing the result failed.
            }
        }
        return 'sent';
    }
}
