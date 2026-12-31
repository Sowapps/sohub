<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

/** Untrusted address reported by one successful launcher invocation. */
final readonly class LaunchedSession
{
    public function __construct(public string $contact, public string $instance) {}
}
