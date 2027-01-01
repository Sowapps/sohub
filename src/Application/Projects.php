<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

use Sowapps\SoHub\Protocol\{Fault,Operation};
use stdClass;

final readonly class Projects
{
    public function __construct(private ProjectStore $store) {}

    public function call(Context $caller, Operation $operation, stdClass $input): Outcome
    {
        if ($caller->channel!=='assistant' || !$caller->source || !$caller->delegation || !$caller->represented
            || !in_array(Operation::Projects,$caller->operations,true)) throw Fault::denied();
        if ($operation===Operation::Projects) {
            return new Outcome($this->store->page($caller,$input->cursor ?? null));
        }
        if ($operation!==Operation::ProjectTrial || !in_array($operation,$caller->operations,true)) throw Fault::denied();
        $change = $input->input;
        // Each grant allows one change followed by its inverse. A replay can
        // recover a receipt only under the exact, still active declaration.
        $revision = $this->store->lockTrial($caller,$change->project_id,$change->trial_id);
        $receipt = $this->store->receipt($caller,$input);
        if ($receipt) return new Outcome($receipt,$input->request_id);
        if ($revision!==$input->expected_revision || $revision>=2 || $change->enabled!==($revision===0)) {
            throw new Fault('revision_conflict',409,'Check the current trial state.');
        }
        return new Outcome($this->store->switchTrial($caller,$input),$input->request_id,true);
    }

    public function confirm(Context $caller, Outcome $outcome): void
    {
        $this->store->confirm($caller,$outcome->result);
    }
}
