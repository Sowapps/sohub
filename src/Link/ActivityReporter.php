<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

use Symfony\Component\Uid\Uuid;

/** Activity is advisory. Never reuse its samples to authorize a delivery. */
final class ActivityReporter
{
    private int $sampleAt = 0;
    private int $refreshAt = 0;
    private ?string $dialog = null;
    private ?string $incident = null;
    private bool $bound = false;
    private ?array $published = null;
    private bool $failed = false;

    public function __construct(private readonly \Closure $sample, private readonly \Closure $report,
        private readonly ?\Closure $offered = null) {}

    public function tick(int $now, int $idleSeconds, array $milestones = []): void
    {
        if ($now < $this->sampleAt) return;
        // Observations are stored at whole-second precision, even during a burst.
        $this->sampleAt = $now + 1;
        $dialog = null;
        $state = ($this->sample)($dialog);
        if ($dialog !== $this->dialog) {
            // A structured sample can precede its first successful poll. Its
            // provisional UUID cannot match a live offer and must not wake anyone.
            $this->bound = $this->offered && $dialog !== null && Activity::structured($dialog);
            $this->incident = $dialog === null ? null : (string) Uuid::v7();
            $this->dialog = $dialog;
        }
        // Keep the bound occurrence until a different dialog or offer is seen. A claim
        // between samples must never turn an answered prompt back into a legacy alert.
        if ($this->bound) {
            $this->incident = ($this->offered)($dialog) ?? $this->incident;
            $milestones['permission_offer'] = true;
        }
        if (!$this->failed && $now < $this->refreshAt && $this->published === [$state, $this->incident, $milestones]) return;
        try {
            ($this->report)($state, $this->incident, $milestones);
            $this->published = [$state, $this->incident, $milestones];
            $this->refreshAt = $now + ($idleSeconds === 1 ? 5 : 7);
            $this->failed = false;
        } catch (\Throwable $error) {
            if (!$this->failed) fwrite(STDERR,"Activity reporting unavailable.\n");
            $this->failed = true;
            $this->sampleAt = $now + ($error instanceof LinkThrottled ? max(1, $error->seconds) : 2);
        }
    }
}
