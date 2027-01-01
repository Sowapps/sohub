<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

interface ContextTarget
{
    /** @return array{used:int, ready:bool}|null */
    public function contextSample(): ?array;

    /** Compacted only after a native receipt. Never repeat an uncertain effect. */
    public function compactContext(int $until): string;
}
