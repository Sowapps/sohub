<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

// Explicit pre-admission refusal. Never infer this from a lost HTTP response.
final class LinkThrottled extends \RuntimeException
{
    public function __construct(public readonly int $seconds)
    {
        parent::__construct('Hub request budget temporarily exhausted.');
    }
}
