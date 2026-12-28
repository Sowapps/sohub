<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

/** Optional on a pinned session. The hub checks access to the exact direct message. */
interface ReactionPublisher
{
    public function reactions(\stdClass $args, bool $write): \stdClass;
}
