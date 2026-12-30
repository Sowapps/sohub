<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Protocol;

use stdClass;

// Validation shared by initial values, condition operands and submitted data.
final class FormField
{
    private const TEXT = ['text','textarea','url','email','tel'];

    public static function check(stdClass $field, array $earlier): void
    {
        self::labels($field, true);
        foreach (['help','placeholder'] as $name) {
            if (isset($field->$name)) self::line($field->$name);
        }
        foreach ($field->blocks ?? [] as $block) {
            if (isset($block->title)) self::line($block->title);
            self::line($block->text, multiline: true);
            // Presentation is inert. Never carry HTML or remote embeds in a block.
            foreach ([$block->title ?? '', $block->text] as $copy) {
                if (preg_match('~<\s*[/!a-z?]|!\[|\]\s*\((?!https://)|(?:javascript|vbscript|data)\s*:~iu', $copy)) {
                    throw Fault::invalid();
                }
            }
        }
        foreach (['visible_if','enabled_if','required_if'] as $name) {
            if (isset($field->$name)) FormRule::check($field->$name, $earlier);
        }
        $select = in_array($field->kind, ['single','multiple'], true);
        if ($select !== (isset($field->options) || isset($field->choices)) || isset($field->choices, $field->options)
            || (!$select && (isset($field->searchable) || isset($field->cards)))) {
            throw Fault::invalid();
        }
        if ($select) {
            $values = self::options($field);
            if ((!isset($field->plan) && !isset($field->action) && count($values) < 2)
                || count(array_unique($values)) !== count($values)) {
                throw Fault::invalid();
            }
            foreach ($values as $value) self::line($value);
            foreach ($field->choices ?? [] as $choice) {
                self::labels($choice, false);
                if (isset($choice->visible_if)) FormRule::check($choice->visible_if, $earlier);
            }
            foreach (['label','en','fr'] as $lang) {
                $seen = [];
                foreach ($field->choices ?? [] as $choice) {
                    $label = $choice->labels->$lang ?? $choice->label;
                    if (isset($seen[$label])) throw Fault::invalid();
                    $seen[$label] = true;
                }
            }
        }
        self::bounds($field);
        if (isset($field->defaults)) {
            if ($field->kind === 'file') throw Fault::invalid();
            self::values($field, $field->defaults);
        }
    }

    private static function labels(stdClass $item, bool $question): void
    {
        foreach ([$item->label, ...(array) ($item->labels ?? [])] as $label) {
            self::line($label);
            if ($question && preg_match('/^[\s\p{Z}]*[!\/#?@]/u', $label)) throw Fault::invalid();
        }
    }

    public static function line(string $value, bool $multiline = false): void
    {
        $single = $multiline ? str_replace(["\n", "\t"], '', $value) : $value;
        if (preg_match('/[\p{Cf}\p{Cc}\p{Zl}\p{Zp}]/u', $single) || !preg_match('/\S/u', $single)) {
            throw Fault::invalid();
        }
    }

    /** Null context for static checks. A submitted answer always supplies the live context. */
    public static function options(stdClass $field, ?array $answers = null): array
    {
        if (isset($field->options)) return $field->options;
        $options = [];
        foreach ($field->choices ?? [] as $choice) {
            if ($answers === null || FormRule::matches($choice->visible_if ?? null, $answers)) {
                $options[] = $choice->value;
            }
        }
        return $options;
    }

    /** Return validated values in display order. Files keep upload order. */
    public static function values(stdClass $field, array $values, ?array $answers = null): array
    {
        if (!array_is_list($values) || !$values || count(array_unique($values)) !== count($values)
            || (!in_array($field->kind, ['multiple','file'], true) && count($values) !== 1)
            || (isset($field->plan) && !Plan::accepts($field, $values))) {
            throw Fault::invalid();
        }
        $kind = $field->kind;
        $value = $values[0];
        if ($kind === 'multiple' || $kind === 'file') {
            self::within($field, count($values));
        }
        if ($kind === 'single' || $kind === 'multiple') {
            $options = self::options($field, $answers);
            if (array_diff($values, $options)) throw Fault::invalid();
            return array_values(array_intersect($options, $values));
        }
        if ($kind === 'file') {
            foreach ($values as $file) {
                Contract::declaration(['type'=>'string','format'=>'uuid'], $file);
            }
            return $values;
        }
        self::line($value, $kind === 'textarea');
        if (in_array($kind, self::TEXT, true)) {
            self::within($field, mb_strlen($value, 'UTF-8'));
            if ($kind === 'email' && !filter_var($value, FILTER_VALIDATE_EMAIL)) throw Fault::invalid();
            if ($kind === 'url' && (!preg_match('~^https?://~i', $value) || str_contains($value, '\\')
                || !filter_var($value, FILTER_VALIDATE_URL) || parse_url($value, PHP_URL_USER) !== null)) {
                throw Fault::invalid();
            }
            if ($kind === 'tel' && (!preg_match('/^\+?[0-9(). -]{3,32}$/D', $value)
                || preg_match_all('/[0-9]/', $value) < 3)) {
                throw Fault::invalid();
            }
        } elseif ($kind === 'boolean') {
            if (!in_array($value, ['true','false'], true)) throw Fault::invalid();
        } else {
            self::within($field, self::scalar($kind, $value));
        }
        return $values;
    }

    private static function within(stdClass $field, int|string $value): void
    {
        [$low, $high, $step] = self::bounds($field);
        if (($low !== null && $value < $low) || ($high !== null && $value > $high)
            || ($step !== null && ($value - ($low ?? 0)) % $step !== 0)) {
            throw Fault::invalid();
        }
    }

    /** An absent lower bound on numbers sets the step origin to zero. */
    private static function bounds(stdClass $field): array
    {
        $kind = $field->kind;
        $slider = $kind === 'slider';
        $lo = $field->min ?? null;
        $hi = $field->max ?? null;
        $step = $field->step ?? ($slider ? '1' : null);
        if ($step !== null && !in_array($kind, ['number','slider'], true)) throw Fault::invalid();
        if (in_array($kind, ['boolean','single'], true)) {
            if ($lo !== null || $hi !== null) throw Fault::invalid();
            return [null, null, null];
        }
        if (in_array($kind, self::TEXT, true) || $kind === 'multiple' || $kind === 'file') {
            $limit = match ($kind) {
                'file' => 4,
                'multiple' => min(count(self::options($field)), 20),
                'textarea' => 4096,
                default => 1000,
            };
            foreach ([$lo, $hi] as $bound) {
                if ($bound !== null && (!preg_match('/^[1-9][0-9]{0,3}$/D', $bound) || (int) $bound > $limit)) {
                    throw Fault::invalid();
                }
            }
            $lo = (int) ($lo ?? 1);
            $hi = (int) ($hi ?? $limit);
        } else {
            if ($lo !== null) $lo = self::scalar($kind, $lo);
            if ($hi !== null) $hi = self::scalar($kind, $hi);
            if ($step !== null) $step = self::decimal($step);
        }
        if (($lo !== null && $hi !== null && $lo > $hi) || ($step !== null && $step <= 0)
            || ($slider && ($lo === null || $hi === null || $hi - $lo < $step))) {
            throw Fault::invalid();
        }
        return [$lo, $hi, $step];
    }

    private static function scalar(string $kind, string $value): int|string
    {
        return match ($kind) {
            'number','slider' => self::decimal($value),
            'date' => preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $value, $date)
                && checkdate((int)$date[2], (int)$date[3], (int)$date[1]) ? $value : throw Fault::invalid(),
            'time' => preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $value) ? $value : throw Fault::invalid(),
            default => throw Fault::invalid(),
        };
    }

    // Fixed point avoids rounding errors on e.g. 0.3 with a step of 0.1.
    private static function decimal(string $value): int
    {
        if (!preg_match('/^(-?)(0|[1-9][0-9]{0,8})(?:\.([0-9]{1,6}))?$/D', $value, $number)) {
            throw Fault::invalid();
        }
        $scaled = (int)$number[2] * 1_000_000 + (int) str_pad($number[3] ?? '', 6, '0');
        return $number[1] === '-' ? -$scaled : $scaled;
    }
}
