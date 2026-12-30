<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

use Closure;

/** Only a live, pinned terminal can offer or receive a permission choice. */
final readonly class TmuxPermission implements PermissionTarget
{
    public function __construct(private HostSession $session, private NativeTranscript $log, private Closure $stopping) {}

    private function active(): bool
    {
        return !($this->stopping)() && $this->session->active() && $this->session->binding === $this->log->editor->target;
    }

    public function observe(): ?array
    {
        return $this->read();
    }

    private function read(?array &$sample = null, ?int &$columns = null, ?int &$offset = null): ?array
    {
        $editor = $this->log->editor;
        if (!$this->active() || !($frame = $editor->frame($columns))
            || !($sample = NativePermission::snapshot($editor->client, $frame))) return null;
        // The text comes only from the live menu. A completed or unrelated turn cannot answer it.
        $offset = $this->log->size();
        $turn = $this->log->running(time()+1);
        if (!$turn || $this->log->size() !== $offset || !$this->active()) return null;
        $fingerprint = hash('sha256', serialize([$this->session->contact, $this->session->instance,
            $turn, $offset, $columns, $sample]));
        return $sample[0] + ['fingerprint'=>$fingerprint];
    }

    public function answer(string $fingerprint, int $choice, int $until, ?PermissionTrace $trace = null): string
    {
        $editor = $this->log->editor;
        try {
            if (hrtime(true) >= $until || !($prompt = $this->read($sample, $columns, $offset))
                || !hash_equals($prompt['fingerprint'], $fingerprint)
                || !in_array($choice, array_column($prompt['choices'], 'id'), true)) return 'failed';
            $allowed = fn () => $this->log->size() === $offset && $this->active();
        } catch (\Throwable) {
            return 'failed';
        }
        $sent = $editor->choosePermission($sample, $columns, $choice, $until, $allowed, $trace);
        if ($sent !== true) return $sent === false ? 'failed' : 'unknown';
        // Confirm only a return to the native editor on this binding. No second press, even if it is slow.
        for ($i = 0; $i < 10 && hrtime(true)+100_000_000 < $until && $this->active(); ++$i) {
            usleep(100_000);
            if (!$editor->matches() && !$editor->matches(null, true)) continue;
            $this->log->verify();
            if ($this->active() && hrtime(true) < $until) {
                $trace?->note(PermissionEvent::EditorObserved);
                return 'answered';
            }
        }
        return 'unknown';
    }
}
