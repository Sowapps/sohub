<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

/** A local, pinned instance. A temporary pause blocks new registration without ending an existing lease. */
interface SessionBinding
{
    public function canRegister(): bool;
    public function attached(): bool;
}
