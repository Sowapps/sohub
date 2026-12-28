<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

/** The adapter is bound to an installed profile. No path or command comes from the caller. */
interface FolderReader
{
    /** @return list<string> */
    public function inspect(string $kind, bool $includeCount): array;
}
