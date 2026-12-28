<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

interface DeviceProfiles
{
    /** Replace the report for the caller's current, owned and visible device or refuse. */
    public function replace(Context $caller, \stdClass $report): void;
}
