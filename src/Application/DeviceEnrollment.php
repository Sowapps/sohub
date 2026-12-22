<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

interface DeviceEnrollment
{
    /** The identity adapter checks the current right and the authenticated origin. */
    public function authorize(Context $requester): void;

    /** Recheck candidate possession and create the device and contact in this transaction. */
    public function attach(Context $requester, string $candidate, string $name): void;
}
