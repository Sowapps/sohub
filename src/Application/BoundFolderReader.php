<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

/** Readers with an independent identity must match the journal assignment. */
interface BoundFolderReader extends FolderReader
{
    public function matches(string $profile, string $host, string $definition): bool;
}
