<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

use Sowapps\SoHub\Protocol\{DeviceProfile, Fault};
use stdClass;

final readonly class DeviceReport
{
    public function __construct(private DeviceProfiles $profiles) {}

    public function sync(Context $caller, stdClass $report): void
    {
        if (!$caller->canManagePersonalDevice()) throw Fault::denied();
        DeviceProfile::check($report);
        $this->profiles->replace($caller, $report);
    }
}
