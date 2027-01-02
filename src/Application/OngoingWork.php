<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

use Sowapps\SoHub\Protocol\{Fault,WorkProgress};
use stdClass;

/** The opening message identifies the work throughout its lifetime. */
final readonly class OngoingWork
{
    public function __construct(
        private string $id,
        private string $author,
        private string $title,
        private ?string $plan,
        private ?array $report,
        private bool $approvalExpired,
        private bool $pending,
        private array $lots = [],
        private ?array $planLots = null,
    ) {}

    public function visible(): ?array
    {
        if ($this->report === null && $this->approvalExpired) return null;
        if ($this->closed()) return null;
        return ['id'=>$this->id,'title'=>$this->title]
            + ($this->report ?? ['state'=>'approved'])
            + ($this->plan === null ? [] : ['plan_id'=>$this->plan])
            + ($this->pending ? ['pending'=>true] : []);
    }

    public function checkOpening(): void
    {
        // Earlier clients never sent progress. A GO alone cannot hold up the next plan.
        if ($this->report && !$this->closed()) {
            throw new Fault('operation_active',409,'Finish the current operation first.');
        }
    }

    public function authored(string $source, int $dueBefore): ?array
    {
        if ($source !== $this->author || !$this->report || $this->closed()) return null;
        $lots = LotProgress::snapshots($this->lots);
        $open = array_filter($lots,static fn ($lot)=>in_array($lot['state'],WorkProgress::OPEN,true));
        $work = $this->visible() + ['lots'=>$lots];
        // Once the last lot closes, the outstanding commitment is the operation itself.
        foreach ($open ?: [$this->report] as $entry) {
            if (strtotime($entry['reported_at']) <= $dueBefore) $work['reminders'][] = $entry['report_id'];
        }
        return $work;
    }

    public function checkReport(string $source, bool $session, string $parent, stdClass $report): void
    {
        if ($this->id !== $parent || $this->author !== $source || ($this->plan && !$session)) {
            throw Fault::hidden();
        }
        if ($this->closed()) throw new Fault('operation_closed',409,'The operation has ended.');
        if (isset($this->report['short']) !== (($report->short ?? null)==='update')) throw Fault::invalid();
        if (isset($report->title) && $this->title !== $report->title) throw Fault::invalid();
        LotProgress::check($report,$this->lots,$this->planLots);
    }

    private function closed(): bool
    {
        return $this->report && !in_array($this->report['state'],WorkProgress::OPEN,true);
    }
}
