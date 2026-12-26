<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

/** Compatibility for the two original clients enrolled before capability declaration. */
final class LegacyMilestones
{
    public static function for(string $client): array
    {
        return match ($client) {
            'codex' => ['queue.report.v1', 'withheld.report.v1'],
            'claude' => ['withheld.report.v1'],
            default => [],
        };
    }
}
