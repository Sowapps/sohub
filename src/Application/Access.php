<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

interface Access
{
    public function admit(string $contextId, bool $poll = false): int;

    public function current(string $contextId): Context;

    public function target(Context $caller, string $contactId): array;
}
