<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

use Sowapps\SoHub\Protocol\Fault;
use stdClass;

// Delivery only wakes the session. A successful claim is a separate, one-time transition.
final class TaskState
{
    private const array OPEN = ['recorded','running','question','answered','cancel_requested'];

    public static function observe(array $task, int $now): string
    {
        $state = $task['data']['state'];
        if (!in_array($state,self::OPEN,true)) return $state;
        if ($state === 'recorded' && !$task['current']) return 'superseded';
        if (strtotime($task['expires_at']) <= $now) return $state === 'recorded' ? 'expired' : 'unknown';
        if ($state === 'recorded' || $state === 'answered') {
            if ($task['withdrawn'] || in_array($task['delivery'],['expired','failed','rejected'],true)) {
                return $state === 'recorded' ? 'cancelled' : 'unknown';
            }
            if ($task['delivery'] === 'unknown' || !$task['delivery']) return 'unknown';
        }
        return $state;
    }

    public static function stale(): Fault
    {
        return new Fault('stale_revision',409,'Review the current action and task status.');
    }

    public static function delivered(array $task): bool
    {
        return in_array($task['delivery'],['transmitted','received','read'],true);
    }

    public static function advance(array $task, string $state, stdClass $input, bool $agent): string
    {
        if (!in_array($state,self::OPEN,true)) throw self::stale();
        if (!$agent) {
            if (isset($input->cancel)) {
                if (!$task['data']['cancellable'] || $state === 'cancel_requested') throw self::stale();
                return $state === 'recorded' ? 'cancelled' : 'cancel_requested';
            }
            if ($state !== 'question') throw self::stale();
            return 'answered';
        }
        if (!self::delivered($task) && $state !== 'cancel_requested') throw self::stale();
        $allowed = match ($state) {
            'recorded' => ['running','failed'],
            'running' => ['running','completed','failed','unknown', ...(!isset($task['data']['form']) ? ['question'] : [])],
            'question' => ['failed','unknown'],
            'answered' => ['running','completed','failed','unknown'],
            'cancel_requested' => ['cancelled','completed','failed','unknown'],
        };
        if (!in_array($input->state,$allowed,true)) throw self::stale();
        return $input->state;
    }
}
