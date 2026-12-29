<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

interface PushNotices
{
    /**
     * Recheck visible notifications without consuming a wake or a delivery.
     * @param list<array{contact:string,kind:string}> $notices
     * @return list<bool> One validity flag per entry, never a new destination.
     */
    public function current(string $context, string $endpoint, array $notices): array;
}
