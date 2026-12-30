<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

use Sowapps\SoHub\Protocol\Fault;
use stdClass;

final readonly class DeviceGuides
{
    public function __construct(private GuideChoices $choices) {}

    public function view(Context $caller, string $device, ?stdClass $change = null): array
    {
        if (!$caller->canManagePersonalDevice()) throw Fault::denied();
        if ($change) self::validate($change);
        $state = $this->choices->open($caller, $device);
        if ($change) {
            $this->decide($device, $state, $change);
            $state = $this->choices->open($caller, $device);
        }
        $items = [];
        foreach (SowappsGuides::EDITIONS as $module=>$editions) {
            $choice = $state['choices'][$module] ?? [];
            $version = max(array_keys($editions));
            $active = $choice['active_version'] ?? null;
            $items[] = [
                'module'=>$module, 'version'=>$version, 'text'=>$editions[$version],
                'revision'=>$choice['revision'] ?? 0, 'active_version'=>$active,
                'active_text'=>$active && $active !== $version ? $editions[$active] ?? null : null,
                'decision'=>$choice['decision'] ?? null, 'decision_version'=>$choice['version'] ?? null,
                'actions'=>self::actions($state['current'], $choice, $version),
            ];
        }
        return ['device_id'=>$device, 'current'=>$state['current'], 'items'=>$items];
    }

    private static function validate(stdClass $change): void
    {
        if (count((array)$change) !== 4 || !is_string($change->module ?? null)
            || !isset(SowappsGuides::EDITIONS[$change->module])
            || !in_array($change->decision ?? null, ['recommend','adopt','decline','withdraw'], true)
            || !is_int($change->version ?? null) || $change->version < 1
            || !is_int($change->expected_revision ?? null) || $change->expected_revision < 0
            || $change->expected_revision > 9007199254740991) {
            throw Fault::invalid();
        }
    }

    private static function actions(bool $current, array $choice, int $version): array
    {
        $last = $choice['version'] ?? 0;
        if ($last > $version) return []; // An older server must never downgrade a later choice.
        if (!$current) return $last < $version ? ['recommend'] : [];
        $actions = [];
        $active = $choice['active_version'] ?? null;
        if ($active !== $version) {
            $actions[] = 'adopt';
            if ($last < $version || $choice['decision'] === 'recommend') $actions[] = 'decline';
        }
        if ($active) $actions[] = 'withdraw';
        return $actions;
    }

    private function decide(string $device, array $state, stdClass $change): void
    {
        $current = $state['current'];
        if ($current === ($change->decision === 'recommend')) throw Fault::denied();
        $choice = $state['choices'][$change->module] ?? [];
        $version = max(array_keys(SowappsGuides::EDITIONS[$change->module]));
        if ($change->version !== $version || $change->expected_revision !== ($choice['revision'] ?? 0)
            || !in_array($change->decision, self::actions($current, $choice, $version), true)) {
            throw new Fault('revision_conflict', 409, 'Review the current guide choice.');
        }
        $active = match ($change->decision) {
            'adopt' => $version,
            'withdraw' => null,
            default => $choice['active_version'] ?? null,
        };
        $this->choices->save($device, $change->module, $change->expected_revision, $change->decision, $version, $active);
    }
}
