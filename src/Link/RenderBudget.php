<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

use Sowapps\SoHub\Protocol\CaptureClaim;

/** One estimate for the current period of one binding. No frame or ticket is retained. */
final class RenderBudget
{
    private ?int $period = null;
    private int $estimate = 0;
    private int $floor = 0;
    private int $ceiling = 0;

    public function allowance(CaptureClaim $claim, int $elapsedMs): int
    {
        if ($claim->period === null) return PaneRender::DEFAULT_MS;
        if ($this->period !== $claim->period) {
            $this->period = $claim->period;
            $this->estimate = max(750,min(8000,$this->period*500));
            $this->floor = max(750,intdiv($this->estimate,2));
            $this->ceiling = min(8000,$this->estimate*2);
        }
        // The live viewer stops 3 s before ticket expiry. Reserve another
        // 4 s for upload and count from poll start, even across slow reads.
        return max(0,min($this->estimate,$claim->remainingMs-max(0,$elapsedMs)-7000));
    }

    public function completed(int $milliseconds): void
    {
        // Weight a successful sample at one quarter, with room for a slower frame.
        $target = max($this->floor,min($this->ceiling,2*$milliseconds));
        $this->estimate = intdiv(3*$this->estimate+$target,4);
    }

    public function timedOut(int $allowance): void
    {
        // A late ticket says nothing about local throughput.
        if ($allowance === $this->estimate) $this->estimate = min($this->ceiling,$this->estimate*2);
    }
}
