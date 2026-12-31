<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

use Symfony\Component\Uid\Uuid;

/** Untrusted address reported by one successful launcher invocation. */
final readonly class LaunchedSession
{
    private function __construct(public string $contact, public string $instance) {}

    public static function fromAddress(string $contact, string $instance): ?self
    {
        return Uuid::isValid($contact) && Uuid::isValid($instance) ? new self($contact,$instance) : null;
    }
}
