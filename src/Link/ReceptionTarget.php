<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

/** Optional capability of a single paired relay. A missing selection suspends new input. */
interface ReceptionTarget
{
    public function configureReception(?array $selection): void;
    public function reception(): TerminalReception;
}
