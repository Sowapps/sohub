<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

interface WorkstationLeases
{
    /** A deployment grant can refresh only its own assignment. No credentials in the result. */
    public function refresh(string $fingerprint, bool $images = false): array;
}
