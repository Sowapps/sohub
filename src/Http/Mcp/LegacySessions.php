<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Http\Mcp;

interface LegacySessions
{
    public function open(string $contextId): string;

    public function resume(string $contextId, string $sessionId, bool $initialize): bool;

    public function close(string $contextId, string $sessionId): bool;
}
