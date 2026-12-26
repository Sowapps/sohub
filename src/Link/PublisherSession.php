<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

/** A publisher cannot select another contact or outlive the session's authority. */
interface PublisherSession
{
    public string $contact { get; }
    public function observe(): bool;
}
