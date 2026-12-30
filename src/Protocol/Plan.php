<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Protocol;

// One answer to one proposal. The hub neither starts nor schedules work.
final class Plan
{
    private const array NIGHT_OPTIONS = ['GO', 'GON'];

    public static function schema(): array
    {
        $line = static fn (int $max) => ['type' => 'string', 'minLength' => 1, 'maxLength' => $max];
        return self::object([
            'key' => $line(32),
            'version' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 9999],
            'title' => $line(120),
            'objective' => $line(300),
            'preview' => $line(240) + ['description' => 'Read-only plan. Give the reason why GO is unavailable.'],
            'night_start' => ['type'=>'string','const'=>'23:00',
                'description'=>'Offer GON for tonight at 23:00 separately from immediate GO. Active proposals only.'],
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
            if (isset($plan->night_start) && (isset($plan->preview) || $question->options !== self::NIGHT_OPTIONS)) {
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

    // Legacy cards may have more labels after GO. Only an explicit offer
    // on the stored parent gives the second value a meaning.
    public static function accepts(\stdClass $field, array $values): bool
    {
        if (isset($field->plan->preview)) return false;
        if (!isset($field->plan->night_start)) return $values === ['GO'];
        return $field->plan->night_start === '23:00' && $field->options === self::NIGHT_OPTIONS
            && ($values === ['GO'] || $values === ['GON']);
    }

    private static function object(array $properties, array $required): array
    {
        return ['type' => 'object', 'properties' => $properties, 'required' => $required, 'additionalProperties' => false];
    }
}
