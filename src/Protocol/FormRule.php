<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Protocol;

use stdClass;

// One level of bounded groups. Declaration order is also evaluation order.
final class FormRule
{
    /** @param array<string,stdClass> $earlier */
    public static function check(stdClass $rule, array $earlier): void
    {
        $atoms = $rule->all ?? $rule->any ?? [$rule->not ?? $rule];
        if ((isset($rule->all) || isset($rule->any) || isset($rule->not)) && count((array) $rule) !== 1) {
            throw Fault::invalid();
        }
        foreach ($atoms as $atom) {
            $source = $earlier[$atom->id] ?? null;
            if (!$source || isset($source->action) || ($atom->op === 'set') === isset($atom->value)) {
                throw Fault::invalid();
            }
            if ($atom->op === 'set') continue;
            // A file has no pre-existing selectable value. A multiple field is a set.
            if ($source->kind === 'file' || ($source->kind === 'multiple') !== ($atom->op === 'contains')) {
                throw Fault::invalid();
            }
            if ($atom->op === 'contains') {
                if (!in_array($atom->value, FormField::options($source), true)) throw Fault::invalid();
            } else {
                FormField::values($source, [$atom->value]);
            }
        }
    }

    /** @param array<string,list<string>> $answers */
    public static function matches(?stdClass $rule, array $answers): bool
    {
        if (!$rule) return true;
        if (isset($rule->not)) return !self::test($rule->not, $answers);
        if (isset($rule->all)) {
            foreach ($rule->all as $atom) {
                if (!self::test($atom, $answers)) return false;
            }
            return true;
        }
        if (isset($rule->any)) {
            foreach ($rule->any as $atom) {
                if (self::test($atom, $answers)) return true;
            }
            return false;
        }
        return self::test($rule, $answers);
    }

    private static function test(stdClass $atom, array $answers): bool
    {
        if (!isset($answers[$atom->id])) return false;
        $values = $answers[$atom->id];
        return match ($atom->op) {
            'set' => true,
            'eq' => $values === [$atom->value],
            'ne' => $values !== [$atom->value],
            'contains' => in_array($atom->value, $values, true),
            default => throw Fault::invalid(),
        };
    }
}
