<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

interface DraftChannel
{
    /** Consume at most one live request before any delivery on this poll. */
    public function handleDraft(DraftTarget $target): bool;
}
