<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

use Sowapps\SoHub\Protocol\Fault;
use Sowapps\SoHub\Protocol\Operation;

interface AuditLog
{
    /** Never pass request bodies, tokens or exception messages to the log. */
    public function record(Context $actor, Operation $operation, Outcome|Fault $result): void;
}
