<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

use Sowapps\SoHub\Protocol\CaptureClaim;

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
    private readonly RenderBudget $budget;
    private ?int $started = null;
    private int $allowance;

    public function __construct(private readonly \Closure $report)
    {
        $this->budget = new RenderBudget();
    }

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
            if ($this->started !== null) {
                $this->budget->completed(intdiv(hrtime(true)-$this->started,1_000_000));
                $this->started = null;
            }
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

    public function request(CaptureClaim $claim, string $grid, int $now, int $pollStarted): void
    {
        if (!$this->ready || $this->render) return;
        $start = hrtime(true);
        $this->allowance = $this->budget->allowance($claim,intdiv($start-$pollStarted,1_000_000));
        if (!$this->allowance) return;
        if ($claim->period !== null) $this->started = $start;
        try {
            $this->ticket = str_starts_with($claim->ticket,'auto/') ? substr($claim->ticket,5) : $claim->ticket;
            $this->render = new PaneRender($grid,$this->allowance);
        } catch (\Throwable $error) {
            $this->unavailable($now,$error);
        }
    }

    private function unavailable(int $now, \Throwable $error): void
    {
        if ($this->started !== null && $error->getMessage()==='timeout') $this->budget->timedOut($this->allowance);
        $this->started = null;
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
