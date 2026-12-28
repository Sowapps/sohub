<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

use Sowapps\SoHub\Protocol\{DeviceProfile, Fault, Operation};
use stdClass;

final readonly class DeviceReport
{
    public function __construct(private DeviceProfiles $profiles) {}

    public function sync(Context $caller, stdClass $report): void
    {
        if (!$caller->source || $caller->represented || $caller->delegation
            || !in_array($caller->channel, ['web','phone'], true)
            || !in_array(Operation::Devices, $caller->operations, true)) {
            throw Fault::denied();
        }
        DeviceProfile::check($report);
        $this->profiles->replace($caller, $report);
    }
}
