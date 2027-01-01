<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

use Sowapps\SoHub\Protocol\Fault;
use stdClass;

/** Validate a sender's measured total against authored reports, never a partial reader page. */
final class LotProgress
{
    public static function check(stdClass $report, array $prior, ?array $plan): void
    {
        $lot = $report->lot ?? null;
        if (!isset($lot->position)) {
            // Once measurement starts, a legacy report cannot overwrite its
            // denominator or close outstanding lots. Emergency stops remain possible.
            if ($prior && (isset($report->percent) || !in_array($report->state,['failed','cancelled'],true))) {
                throw Fault::invalid();
            }
            return;
        }
        if ($plan !== null && (count($plan)!==$lot->total
            || $plan[$lot->position-1]['name']!==$lot->name)) throw Fault::invalid();

        $states = [];
        $positions = [];
        foreach ($prior as $entry) {
            $id = $entry['id'];
            $positions[$entry['position']] = $id;
            if ($entry['total']!==$lot->total || ($id===$lot->id
                && ($entry['position']!==$lot->position || $entry['name']!==$lot->name))) throw Fault::invalid();
            $states[$id] = $entry['state'];
            if (isset($entry['completed_lot_id'])) $states[$entry['completed_lot_id']] = 'completed';
        }
        if (($positions[$lot->position] ?? $lot->id)!==$lot->id
            || !in_array($states[$lot->id] ?? 'running',['running','waiting'],true)) throw Fault::invalid();
        if (isset($lot->completed_lot_id)) {
            $previous = $lot->completed_lot_id;
            if (!in_array($states[$previous] ?? null,['running','waiting'],true)) throw Fault::invalid();
            $states[$previous] = 'completed';
        }
        $states[$lot->id] = $lot->state;
        $done = count(array_keys($states,'completed',true));
        if ($report->percent!==intdiv(100*$done,$lot->total)
            || ($report->state==='completed' && $done!==$lot->total)) throw Fault::invalid();
    }
}
