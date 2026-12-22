<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

use Sowapps\SoHub\Protocol\Operation;

interface DeliveryTransport
{
    /** A single authenticated call. Throw on failure. Never retry a write. */
    public function exchange(Operation $operation, array $parameters): string;
}
