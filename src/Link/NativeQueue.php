<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

/** Separate next-turn input during work. Guidance alone cannot advertise this. */
interface NativeQueue
{
    public function nativeQueue(): bool;
    public function readyForQueue(string $delivery): bool;
}
