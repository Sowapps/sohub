<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

use Closure;

/** Keep only a short-lived comparison, consume it even on refusal. */
final class TmuxDraft implements DraftTarget
{
    private ?array $last = null;

    public function __construct(private readonly HostSession $session, private readonly NativeTranscript $log,
        private readonly Closure $stopping) {}

    private function current(): bool
    {
        $this->log->verify();
        return !($this->stopping)() && $this->session->active()
            && $this->session->binding === $this->log->editor->target && $this->log->idle();
    }

    public function handleDraft(string $ticket, ?string $preview, int $until): array
    {
        $previous = $this->last;
        $this->last = null;
        $fail = ['state'=>'failed'];
        if (!$this->current() || hrtime(true)>=$until) return $fail;
        $editor = $this->log->editor;
        $read = $preview === null ? $editor->liveFrame(...) : $editor->frame(...);
        $frame = $read($width);
        if (!$frame || ($text=$editor->client->visibleInput(...[...$frame,$width]))===null) return $fail;
        usleep(100000);
        if (!$this->current() || $frame!==$read($columns) || $columns!==$width || hrtime(true)>=$until) return $fail;
        $identity = [hash('sha256',$text),$frame[1],$frame[2],$width];
        if ($preview===null) {
            $this->last = [$ticket,$identity,hrtime(true)+20_000_000_000];
            return ['state'=>'ready','text'=>$text];
        }
        if (!$previous || $previous[0]!==$preview || $previous[1]!==$identity || $previous[2]<=hrtime(true)) return $fail;
        return ['state'=>$editor->clearVisible($frame,$width,$this->log,$until)];
    }
}
