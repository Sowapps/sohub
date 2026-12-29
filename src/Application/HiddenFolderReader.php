<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

/** Optional capability. The adapter must independently check the installed host policy. */
interface HiddenFolderReader extends FolderReader
{
    /** @return list<string> */
    public function inspectHidden(string $kind, bool $includeCount): array;
}
