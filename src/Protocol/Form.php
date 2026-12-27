<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Protocol;

use stdClass;

// Dynamic questions inside the existing text message. Pure data rules only:
// no user supplied code, no markup, no transport or authorization decisions.
final class Form
{
    private const ID = '/^[a-z][a-z0-9_]{0,31}$/D';
    private const LINE = '/^[^\x00-\x1F\x7F-\x9F\x{2028}\x{2029}]+$/Du';

    /** Context free checks of a messages.send input (already schema valid). */
    public static function check(stdClass $input): void
    {
        $content = $input->content;
        if (isset($content->actions)) MessageActions::check($content);
        $form = $content->form ?? null;
        $answers = $content->answers ?? null;
        // Parts refer to existing projections. A caption never becomes an interactive part.
        $composite = isset($content->parts);
        $images = $content->images ?? [];
        if ($composite !== isset($content->caption)
            || ($composite && (!$form || $content->parts !== ($images ? ['images','interaction'] : ['interaction'])
                || ($images && !isset($input->in_reply_to)) || count(array_unique($images)) !== count($images)))) {
            throw Fault::invalid();
        }
        if ($form === null && $answers === null) {
            return;
        }
        if (($form !== null && $answers !== null) || isset($content->timing) || (!$composite && $images)) {
            throw Fault::invalid();
        }
        $ids = [];
        if ($form !== null) {
            if (isset($input->in_reply_to) && !$composite) {
                throw Fault::invalid();
            }
            foreach ($form as $index => $question) {
                self::id($question->id, $ids);
                self::line($question->label);
                if (preg_match('/^[\s\p{Z}]*[!\/#?@]/u',$question->label)) throw Fault::invalid();
                $options = $question->options ?? null;
                if (isset($question->action)) {
                    if ($index !== 0 || $question->id !== 'action' || isset($question->plan)
                        || $question->kind !== 'single' || !$question->required
                        || !preg_match('/^[a-z][a-z0-9_-]{0,31}$/D', $question->action->key)
                        || !$options || count($options) !== 1 || mb_strlen($options[0], 'UTF-8') > 80
                        || preg_match('/^\s*GO\s*$/iuD', $options[0])) {
                        throw Fault::invalid();
                    }
                    self::line($options[0]);
                    continue;
                }
                if ($question->kind === 'text') {
                    if ($options !== null) {
                        throw Fault::invalid();
                    }
                    continue;
                }
                if ($options === null || (!isset($question->plan) && count($options) < 2)
                    || count(array_unique($options)) !== count($options)) {
                    throw Fault::invalid();
                }
                array_map(self::line(...), $options);
            }
            Plan::check($form, self::line(...));
            return;
        }
        if (!isset($input->in_reply_to)) {
            throw Fault::invalid();
        }
        foreach ($answers as $answer) {
            self::id($answer->id, $ids);
            if (count(array_unique($answer->values)) !== count($answer->values)) {
                throw Fault::invalid();
            }
            array_map(self::line(...), $answer->values);
        }
    }

    /**
     * Validate answers against their form and return the one canonical text.
     * Required cardinality: text and single take exactly one value, multiple at
     * least one; an optional question may be omitted, never empty.
     * Lines follow form order, "<label>: <value>[, <value>]" with every value
     * JSON quoted and multiple values in option order; "(no answer)" if omitted.
     */
    public static function render(array $form, array $answers): string
    {
        $byId = [];
        foreach ($answers as $answer) {
            $byId[$answer->id] = $answer;
        }
        if (count($byId) !== count($answers) || array_diff_key($byId, array_flip(array_map(fn ($q) => $q->id, $form)))) {
            throw Fault::invalid();
        }
        $lines = [];
        foreach ($form as $question) {
            $answer = $byId[$question->id] ?? null;
            if ($answer === null) {
                if ($question->required) {
                    throw Fault::invalid();
                }
                $lines[] = $question->label.': (no answer)';
                continue;
            }
            $values = $answer->values;
            // Older clients offered alternatives on plans. Only GO can close one now.
            if (isset($question->plan) && $values !== ['GO']) {
                throw Fault::invalid();
            }
            if ($question->kind !== 'multiple' && count($values) !== 1) {
                throw Fault::invalid();
            }
            if ($question->kind !== 'text') {
                if (array_diff($values, $question->options)) {
                    throw Fault::invalid();
                }
                $values = array_values(array_intersect($question->options, $values));
            }
            $lines[] = $question->label.': '.implode(', ', array_map(
                static fn (string $value) => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                $values,
            ));
        }
        $rendered = implode("\n", $lines);
        if (strlen(json_encode($rendered, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            | JSON_HEX_APOS | JSON_THROW_ON_ERROR)) > 850) {
            throw Fault::invalid();
        }
        return $rendered;
    }

    /** Key order independent form, since stored JSON does not keep the wire order. */
    public static function canon(mixed $value): string
    {
        return json_encode(self::sorted($value), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private static function sorted(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $fields = (array) $value;
            ksort($fields, SORT_STRING);
            return (object) array_map(self::sorted(...), $fields);
        }
        return is_array($value) ? array_map(self::sorted(...), $value) : $value;
    }

    private static function id(string $id, array &$seen): void
    {
        if (!preg_match(self::ID, $id) || isset($seen[$id])) {
            throw Fault::invalid();
        }
        $seen[$id] = true;
    }

    private static function line(string $value): void
    {
        if (preg_match('/\p{Cf}/u',$value) || !preg_match(self::LINE, $value) || !preg_match('/\S/u', $value)) {
            throw Fault::invalid();
        }
    }
}
