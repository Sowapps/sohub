<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

/** Optional pre-dispatch check. The adapter still rechecks eligibility immediately before submission. */
interface DeliveryReadiness
{
    public function ready(?string $delivery = null, ?int $guideAt = null): bool;
}
