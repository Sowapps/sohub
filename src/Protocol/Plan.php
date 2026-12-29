<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Protocol;

// A described work plan attached to a single GO question. Data only: a GO is the person's
// answer, never a permission granted by the hub. The agent still checks its own scope.
final class Plan
{
    public static function schema(): array
    {
        $line = static fn (int $max) => ['type' => 'string', 'minLength' => 1, 'maxLength' => $max];
        return self::object([
            'key' => $line(32),
            'version' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 9999],
            'title' => $line(120),
            'objective' => $line(300),
            'preview' => $line(240) + ['description' => 'Read-only plan. Give the reason why GO is unavailable.'],
            'schedule_unavailable' => self::object([
                'time' => $line(5), 'reason' => $line(160),
            ], ['time', 'reason']),
            'duration' => $line(40),
            'progress' => $line(60),
            'lots' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 12, 'items' => self::object([
                'name' => $line(80), 'result' => $line(240), 'duration' => $line(40),
                'style' => ['type' => 'string', 'enum' => ['regular', 'opening']],
            ], ['name', 'result', 'duration'])],
        ], ['key', 'version', 'title', 'duration', 'progress', 'lots']);
    }

    /** @param callable(string): void $line rejects control characters and line breaks */
    public static function check(array $form, callable $line): void
    {
        foreach ($form as $question) {
            if (!isset($question->plan)) {
                continue;
            }
            $plan = $question->plan;
            if ($question->label !== 'Plan '.$plan->key.' · version '.$plan->version
                || count($form) !== 1 || $question->id !== 'decision' || $question->kind !== 'single'
                || $question->required !== true || ($question->options[0] ?? null) !== 'GO') {
                throw Fault::invalid();
            }
            foreach (['key', 'title', 'objective', 'preview', 'duration', 'progress'] as $field) {
                if (isset($plan->$field)) {
                    $line($plan->$field);
                }
            }
            if (isset($plan->schedule_unavailable)) {
                $display = $plan->schedule_unavailable;
                if (!isset($plan->preview) || !preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/D', $display->time)) {
                    throw Fault::invalid();
                }
                $line($display->reason);
            }
            foreach ($plan->lots as $lot) {
                array_map($line, [$lot->name, $lot->result, $lot->duration]);
            }
        }
    }

    private static function object(array $properties, array $required): array
    {
        return ['type' => 'object', 'properties' => $properties, 'required' => $required, 'additionalProperties' => false];
    }
}
