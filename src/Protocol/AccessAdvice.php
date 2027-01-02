<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Protocol;

/** Public, non-identifying recovery hints. Never include a target or another grant. */
final class AccessAdvice
{
    public static function for(string $reason): array
    {
        [$owner, $remedy] = match ($reason) {
            'permission_required' => ['owner', 'Check the current rights for this connection before requesting a change.'],
            'unsupported' => ['client', 'Check whether the chosen interface and target support this feature.'],
            'not_configured' => ['administrator', 'Check service configuration before retrying.'],
            'offline' => ['operator', 'Wait for an eligible device to reconnect and read the offer again.'],
            'unavailable' => ['client', 'Check service status and the original receipt before retrying.'],
            default => ['client', 'Check the current selection. Do not infer whether a resource exists.'],
        };
        return ['reason'=>$reason, 'owner'=>$owner, 'remedy'=>$remedy];
    }
}
