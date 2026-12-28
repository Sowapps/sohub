<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

interface WorkstationRequests
{
    /** Return the same receipt for an unexpired retry, or null when full. */
    public function stage(WorkstationPrints $prints): ?string;

    /** Return public, unverified data only during the review window. */
    public function find(string $receipt): ?WorkstationPrints;
}
