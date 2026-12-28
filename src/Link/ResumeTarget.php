<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

/** Leave history without sending input to the client. False means refusal. Throw on uncertainty. */
interface ResumeTarget
{
    public function resumeHistory(int $until): bool;
}
