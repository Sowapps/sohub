<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

interface AuditKeys
{
    /** Return a dedicated, unwrapped authentication key for one organization. */
    public function forOrganization(string $organization): string;
}
