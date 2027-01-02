<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

use Sowapps\SoHub\Protocol\{Fault,WorkProgress};
use stdClass;

/** Validate a sender's measured total against authored reports, never a partial reader page. */
final class LotProgress
{
    /** Latest snapshot per measured position, including simultaneous completions. */
    public static function snapshots(array $prior): array
    {
        $lots = [];
        foreach ($prior as $entry) {
            $completed = $entry['completed_lot_id'] ?? null;
            unset($entry['completed_lot_id']);
            if ($completed && isset($lots[$completed])) {
                $lots[$completed] = ['state'=>'completed','report_id'=>$entry['report_id'],
                    'reported_at'=>$entry['reported_at']] + $lots[$completed];
            }
            $lots[$entry['id']] = $entry;
        }
        return array_values($lots);
    }

    public static function check(stdClass $report, array $prior, ?array $plan): void
    {
        $lot = $report->lot ?? null;
        $measured = isset($lot->position);
        if (!$measured && !$prior) return;
        $total = $measured ? $lot->total : $prior[0]['total'];
        if ($measured && $plan !== null && (count($plan)!==$lot->total
            || $plan[$lot->position-1]['name']!==$lot->name)) throw Fault::invalid();

        $states = [];
        $positions = [];
        foreach ($prior as $entry) {
            $id = $entry['id'];
            $positions[$entry['position']] = $id;
            if ($entry['total']!==$total || ($measured && $id===$lot->id
                && ($entry['position']!==$lot->position || $entry['name']!==$lot->name))) throw Fault::invalid();
            $states[$id] = $entry['state'];
            if (isset($entry['completed_lot_id'])) $states[$entry['completed_lot_id']] = 'completed';
        }
        // A separate summary can close a measured plan after its last lot.
        // A stop must remain possible even when the caller has lost its lot state.
        if (!$measured) {
            if (isset($lot)) throw Fault::invalid();
            $done = count(array_keys($states,'completed',true));
            if (isset($report->percent) && $report->percent!==intdiv(100*$done,$total)) throw Fault::invalid();
            if (in_array($report->state,['failed','cancelled'],true)) return;
            if ($report->state!=='completed' || $done!==$total) throw Fault::invalid();
            return;
        }
        if (($positions[$lot->position] ?? $lot->id)!==$lot->id
            || !in_array($states[$lot->id] ?? 'running',WorkProgress::OPEN,true)) throw Fault::invalid();
        if (isset($lot->completed_lot_id)) {
            $previous = $lot->completed_lot_id;
            if (!in_array($states[$previous] ?? null,WorkProgress::OPEN,true)) throw Fault::invalid();
            $states[$previous] = 'completed';
        }
        $states[$lot->id] = $lot->state;
        $done = count(array_keys($states,'completed',true));
        if ($report->percent!==intdiv(100*$done,$lot->total)
            || ($report->state==='completed' && $done!==$lot->total)) throw Fault::invalid();
    }
}
