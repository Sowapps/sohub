<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

interface TextReader
{
    /** Only an installed profile, host and definition select the local root. */
    public function read(string $profile, string $host, string $definition, string $relative): ?string;
}
