<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Protocol;

use stdClass;

// Questions inside a text message. No transport, stored files or authority here.
final class Form
{
    private const ID = '/^[a-z][a-z0-9_]{0,31}$/D';

    public static function schema(): array
    {
        $labels = self::object(['en' => self::string(200), 'fr' => self::string(200)], ['en','fr']);
        $atom = self::object([
            'id' => self::string(32), 'op' => ['enum' => ['eq','ne','contains','set']], 'value' => self::string(4096),
        ], ['id','op']);
        $rule = self::object($atom['properties'] + [
            'all' => self::items($atom, 8), 'any' => self::items($atom, 8), 'not' => $atom,
        ], []) + [
            'oneOf' => [['required'=>['id','op']], ['required'=>['all']], ['required'=>['any']], ['required'=>['not']]],
            'description' => 'Refer to earlier answers only. Omit value for set. Use one atom or a single group.',
        ];
        return self::items(self::object([
            'id' => self::string(32) + ['pattern' => '^[a-z][a-z0-9_]{0,31}$'],
            'label' => self::string(200), 'labels' => $labels,
            'kind' => ['enum' => ['text','textarea','email','url','tel','number','date','time','boolean',
                'single','multiple','slider','file']],
            'required' => ['type' => 'boolean'],
            'help' => self::string(500), 'placeholder' => self::string(200),
            'defaults' => self::items(self::string(4096), 20),
            'min' => self::string(32), 'max' => self::string(32), 'step' => self::string(32),
            'options' => self::items(self::string(100), 100) + [
                'description' => 'Two or more values for a choice. One for a plan GO or named action.',
            ],
            'choices' => self::items(self::object([
                'value' => self::string(100), 'label' => self::string(200), 'labels' => $labels,
                'visible_if' => $rule,
            ], ['value','label']), 100, 2),
            'searchable' => ['type' => 'boolean'],
            'cards' => ['type' => 'boolean', 'description' => 'Show a single or multiple choice as selectable cards.'],
            'visible_if' => $rule, 'enabled_if' => $rule, 'required_if' => $rule,
            'page' => ['type'=>'integer','minimum'=>1,'maximum'=>16],
            'review' => ['type'=>'boolean'],
            'blocks' => self::items(self::object([
                'kind' => ['enum'=>['markdown','callout','card','slide']],
                'title' => self::string(200), 'text' => self::string(4096),
            ], ['kind','text']), 8),
            'plan' => Plan::schema(),
            'action' => self::object([
                'key' => self::string(32),
                'version' => ['type'=>'integer','minimum'=>1,'maximum'=>9999],
            ], ['key','version']),
        ], ['id','label','kind','required']), 32);
    }

    public static function answersSchema(): array
    {
        return self::items(self::object([
            'id' => self::string(32), 'values' => self::items(self::string(4096), 20),
        ], ['id','values']), 32);
    }

    private static function string(int $max): array
    {
        return ['type'=>'string','minLength'=>1,'maxLength'=>$max];
    }

    private static function items(array $items, int $max, int $min=1): array
    {
        return ['type'=>'array','minItems'=>$min,'maxItems'=>$max,'items'=>$items];
    }

    private static function object(array $properties, array $required): array
    {
        return ['type'=>'object','properties'=>$properties,'required'=>$required,'additionalProperties'=>false];
    }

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
        if ($form === null && $answers === null) return;
        if (($form !== null && $answers !== null) || isset($content->timing) || (!$composite && $images)) {
            throw Fault::invalid();
        }
        if ($form !== null) {
            if (isset($input->in_reply_to) && !$composite) throw Fault::invalid();
            self::questions($form);
            return;
        }
        if (!isset($input->in_reply_to)) throw Fault::invalid();
        self::index($answers);
    }

    /** Validate a standalone form, e.g. a parameter list before registration. */
    public static function definition(array $form): void
    {
        Contract::declaration(self::schema(), $form);
        self::questions($form);
    }

    private static function questions(array $form): void
    {
        if (!array_is_list($form)) throw Fault::invalid();
        $earlier = [];
        $page = 1;
        foreach ($form as $index => $question) {
            $next = $question->page ?? 1;
            if (!preg_match(self::ID, $question->id) || isset($earlier[$question->id])
                || ($index && isset($question->review)) || (!$index && $next !== 1)
                || $next < $page || $next > $page + 1) {
                throw Fault::invalid();
            }
            $page = $next;
            if (isset($question->plan) || isset($question->action)) {
                // A decision cannot be relabelled, hidden, preselected or given a second meaning.
                $allowed = ['id','label','kind','required','options'];
                if (isset($question->plan)) {
                    $allowed[] = 'plan';
                } else {
                    array_push($allowed, 'action', 'review');
                    $button = $question->options[0] ?? '';
                    if ($index !== 0 || $question->id !== 'action' || $question->kind !== 'single' || !$question->required
                        || !preg_match('/^[a-z][a-z0-9_-]{0,31}$/D', $question->action->key)
                        || count($question->options ?? []) !== 1 || mb_strlen($button, 'UTF-8') > 80
                        || preg_match('/^\s*GO\s*$/iuD', $button)) {
                        throw Fault::invalid();
                    }
                }
                if (array_diff(array_keys((array) $question), $allowed)) throw Fault::invalid();
            }
            FormField::check($question, $earlier);
            $earlier[$question->id] = $question;
        }
        Plan::check($form, FormField::line(...));
    }

    private static function index(array $answers): array
    {
        if (!array_is_list($answers)) throw Fault::invalid();
        $byId = [];
        foreach ($answers as $answer) {
            if (!preg_match(self::ID, $answer->id) || isset($byId[$answer->id])
                || !array_is_list($answer->values) || count(array_unique($answer->values)) !== count($answer->values)) {
                throw Fault::invalid();
            }
            foreach ($answer->values as $value) FormField::line($value, multiline: true);
            $byId[$answer->id] = $answer->values;
        }
        return $byId;
    }

    /**
     * Resolve only earlier accepted answers. Defaults are hints, never evidence.
     * The original label and stable values give one text in every locale.
     */
    public static function render(array $form, array $answers): string
    {
        Contract::declaration(self::answersSchema(), $answers);
        $pending = self::index($answers);
        $accepted = $lines = $files = [];
        foreach ($form as $question) {
            $id = $question->id;
            if (!FormRule::matches($question->visible_if ?? null, $accepted)
                || !FormRule::matches($question->enabled_if ?? null, $accepted)) {
                // Any value supplied for this field remains pending and is refused.
                continue;
            }
            if (!isset($pending[$id])) {
                if ($question->required || (isset($question->required_if)
                    && FormRule::matches($question->required_if, $accepted))) {
                    throw Fault::invalid();
                }
                $lines[] = $question->label.': (no answer)';
                continue;
            }
            $values = FormField::values($question, $pending[$id], $accepted);
            if ($question->kind === 'file') {
                if (array_intersect($files, $values)) throw Fault::invalid();
                array_push($files, ...$values);
            }
            unset($pending[$id]);
            $accepted[$id] = $values;
            $lines[] = $question->label.': '.implode(', ', array_map(
                static fn (string $value) => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                $values,
            ));
        }
        $rendered = implode("\n", $lines);
        if ($pending || strlen($rendered) > 8192) throw Fault::invalid();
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
}
