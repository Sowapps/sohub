<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

/** Opt in only when all members can share one native effect and one proof. */
interface BatchPrompt extends GuardedPrompt
{
    public function acceptsBatch(): bool;
}
