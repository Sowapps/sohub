<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

final class LocalAuditKeys implements AuditKeys
{
    public function forOrganization(string $organization): string
    {
        $key = file_get_contents(getenv('SOHUB_AUDIT_KEY_FILE'));
        if (!is_string($key) || strlen($key) !== 32) throw new \RuntimeException('Audit key missing.');
        return hash_hkdf('sha256', $key, 32, 'sohub.audit.v1.'.$organization);
    }
}
