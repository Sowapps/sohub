<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

/** Optional poll extension. Only a normal dispatch authorizes input. */
interface SteeringStatus
{
    public function hubQueue(): bool;

    /** Replace the previous observation even on an empty page. */
    public function reviewQueue(?string $message): void;

    /** The requested intervention has stayed at the hub. */
    public function blocked(string $message, string $contact, string $instance): void;
}
