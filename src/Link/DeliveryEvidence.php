<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

/** The same pending acknowledgement may survive a transport interruption. Never repeat the input. */
interface DeliveryEvidence
{
    public function acknowledgement(): ?array;

    public function evidence(?array $ack, ?int $revision = null): void;
}
