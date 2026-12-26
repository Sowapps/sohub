<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

/** A cancellation is a semantic action. No network caller supplies terminal keys. */
interface CancelTarget
{
    /** A local identity only for a positively recognized, safely dismissible native widget. */
    public function widget(): ?string;

    /** With a widget, recheck the identical widget at the write boundary. A manual press needs no match. */
    public function cancel(?string $widget, int $until): string;

    /** Positive evidence of an empty native editor on the original instance. */
    public function emptyEditor(): bool;
}
