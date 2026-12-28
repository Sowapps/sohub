<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

interface PushRecovery
{
    /**
     * Keep an existing opt-in working after a new sign-in or a replaced endpoint.
     * A gone destination may authorize a replacement for one day without being enabled itself.
     * Only the previous URL may be replaced by its lowercase sha256: fingerprint.
     *
     * @return array{enabled: bool, replaceable?: bool}
     */
    public function recover(string $context, string $endpoint, string $previous = ''): array;

    /** A worker retry names the same wakeup. Check the current grant and target again. */
    public function wake(string $context, string $endpoint, string $requestId): array;
}
