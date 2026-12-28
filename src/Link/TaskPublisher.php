<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

// Optional on a pinned publisher. No caller-selected contact or arbitrary operation.
interface TaskPublisher
{
    public function task(string $kind, \stdClass $args): \stdClass;
}
