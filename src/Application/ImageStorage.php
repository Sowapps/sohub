<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

/** Private image bytes, addressed only by server-generated storage IDs. */
interface ImageStorage
{
    public function enabled(): bool;

    /**
     * Create exclusively or resume from the committed offset, discarding any uncommitted tail.
     * Return only after a durable write. A failed create must leave no new object.
     */
    public function write(string $id, int $offset, string $chunk, bool $create): void;

    public function read(string $id): string;

    /** True when the object has been removed or was already absent. */
    public function delete(string $id): bool;
}
