<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

use Sowapps\SoHub\Protocol\CaptureClaim;

interface CaptureRequests
{
    /** Claim a pending terminal image ticket for this exact host binding, if any. */
    public function poll(string $context, string $contact, string $instance): ?CaptureClaim;
}
