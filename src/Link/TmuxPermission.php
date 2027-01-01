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

    private function read(?array &$sample = null, ?int &$columns = null, ?int &$offset = null, ?string &$turn = null): ?array
    {
        $editor = $this->log->editor;
        if (!$this->active()) return null;
        $frame = $editor->frame($columns);
        if (!$frame) {
            if ($this->active() && $editor->current()) throw new PermissionReadPending();
            return null;
        }
        if (!($sample = NativePermission::snapshot($editor->client, $frame))) return null;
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
            if (hrtime(true) >= $until || !($prompt = $this->read($sample, $columns, $offset, $turn))
                || !hash_equals($prompt['fingerprint'], $fingerprint)
                || !in_array($choice, array_column($prompt['choices'], 'id'), true)) return 'failed';
            $allowed = fn () => $this->log->size(beforeWrite: true) === $offset && $this->active();
        } catch (\Throwable) {
            return 'failed';
        }
        $sent = $editor->choosePermission($sample, $columns, $choice, $until, $allowed, $trace);
        if ($sent !== true) return $sent === false ? 'failed' : 'unknown';
        return $this->follow($sample[0], $offset, $turn, $until, $trace);
    }

    /** Compare visible content, independent of animation. Never use a single transient frame as a receipt. */
    private function follow(array $original, int $offset, string $turn, int $until, ?PermissionTrace $trace): string
    {
        $editor = $this->log->editor;
        $previous = null;
        $state = 'unknown';
        for ($i = 0; $i < 10 && hrtime(true)+100_000_000 < $until && $this->active(); ++$i) {
            usleep(100_000);
            $observation = null;
            if ($frame = $editor->frame($columns)) {
                $observation = NativePermission::snapshot($editor->client, $frame)[0] ?? null;
                if (!$observation && ($editor->client->matches(...[...$frame,null,false,[],null,$columns])
                    || $editor->client->matches(...[...$frame,null,true,[],null,$columns]))) $observation = 'editor';
            }
            $state = 'unknown';
            if (!$observation || $observation !== $previous) {
                $previous = $observation;
                continue;
            }
            $this->log->verify();
            if (!$this->active() || !$editor->current() || hrtime(true) >= $until) return 'unknown';
            if ($observation === 'editor') {
                // A later turn can also show the empty editor. Its screen
                // cannot confirm receipt of a choice for the previous turn.
                $running = $this->log->running(time()+1);
                if (($running!==null && $running!==$turn) || !$this->active()
                    || !$editor->current() || hrtime(true)>=$until) return 'unknown';
                $trace?->note(PermissionEvent::EditorObserved);
                return 'answered';
            }
            if ($observation !== $original) return 'different';
            $state = 'identical';
        }
        if ($state === 'identical' && $this->log->nextPermission($original['text'], $turn, $offset)) $state = 'successor';
        return $this->active() && $editor->current() && hrtime(true) < $until ? $state : 'unknown';
    }
}
