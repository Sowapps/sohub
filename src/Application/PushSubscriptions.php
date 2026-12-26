<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

interface PushSubscriptions
{
    /** Check access again on every change, status query and wakeup. */
    public function change(string $context, string $action, string $endpoint): array;
}
