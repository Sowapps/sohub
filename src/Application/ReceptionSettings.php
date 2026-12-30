<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

interface ReceptionSettings
{
    /** A null contact selects server defaults. The store resolves the device from the authorized contact. */
    public function view(Context $caller, ?string $contact, ?\stdClass $change): array;

    /** Only an active bound instance receives the effective flat policy. No paths leave a host. */
    public function forHost(Context $host, string $contact): ?array;
}
