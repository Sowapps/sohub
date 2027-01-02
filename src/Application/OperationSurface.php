<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

use Sowapps\SoHub\Protocol\Operation;

/** Transport compatibility is independent of today's grants. */
final class OperationSurface
{
    public static function http(Operation $op, bool $web): bool
    {
        return (!$op->sessionOnly() || ($op->action() && !$web))
            && (!$op->hostOnly() || !$web) && (!$op->humanOnly() || $web);
    }

    public static function mcp(Context $caller): array
    {
        return array_values(array_filter(Operation::cases(), static function (Operation $op) use ($caller) {
            if ($caller->channel !== 'assistant') return !$op->hostOnly() && !$op->humanOnly();
            if (!$caller->source) return in_array($op, [Operation::Devices, Operation::Contacts], true);
            return AssistantRights::supports($op) || in_array($op, [
                Operation::Resolve, Operation::Document, Operation::Projects, Operation::ProjectTrial,
            ], true);
        }));
    }
}
