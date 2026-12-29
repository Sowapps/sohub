<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

/** Recover one authorized host binding. A successful check is not a delivered frame. */
final class CaptureAvailability
{
    private const array DELAYS = [2,5,15,60];
    private int $failures = 0;
    private int $retryAt = 0;
    private bool $ready = false;
    private ?PaneRender $render = null;
    private ?string $ticket = null;
    private bool $incident = false;

    public function __construct(private readonly \Closure $report) {}

    public function available(): bool
    {
        return $this->ready;
    }

    public function rendering(): bool
    {
        return $this->render !== null;
    }

    /** Caller supplies monotonic seconds. A failed check never blocks session registration or eligibility. */
    public function refreshCaptureAvailability(int $now): ?array
    {
        try {
            if (!$this->render) {
                if ($this->ready || $now < $this->retryAt) return null;
                $this->probeRenderer();
            }
            $png = $this->render->poll();
            if ($png === null) return null;
            $ticket = $this->ticket;
            $this->ticket = $this->render = null;
            $this->ready = true;
            if ($this->incident) ($this->report)('ready',0);
            $this->incident = false;
            $this->failures = 0;
            return $ticket === null ? null : [$ticket,$png];
        } catch (\Throwable $error) {
            $this->unavailable($now,$error);
            return null;
        }
    }

    private function probeRenderer(): void
    {
        $this->render = new PaneRender(null);
    }

    public function request(string $ticket, string $grid, int $now): void
    {
        if (!$this->ready || $this->render) return;
        try {
            $this->ticket = $ticket;
            $this->render = new PaneRender($grid);
        } catch (\Throwable $error) {
            $this->unavailable($now,$error);
        }
    }

    private function unavailable(int $now, \Throwable $error): void
    {
        $this->ticket = $this->render = null;
        $this->ready = false;
        $seconds = self::DELAYS[min($this->failures++,count(self::DELAYS)-1)];
        $this->retryAt = $now+$seconds;
        $reason = $error->getMessage();
        if (!in_array($reason,['input','output','renderer','timeout','pipes','start'],true)) $reason='unknown';
        if (!$this->incident) ($this->report)($reason,$seconds);
        $this->incident = true;
    }
}
