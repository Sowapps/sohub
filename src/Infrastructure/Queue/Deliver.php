<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure\Queue;

final readonly class Deliver
{
    public function __construct(public string $deliveryId) {}
}
