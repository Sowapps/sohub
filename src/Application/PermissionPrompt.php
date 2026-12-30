<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

use Sowapps\SoHub\Protocol\Fault;
use stdClass;
use Symfony\Component\Uid\Uuid;

/** Preserve every offered option, its number, order and wording. Never infer a default. */
final readonly class PermissionPrompt
{
    private function __construct(public string $id, public string $text, public array $choices) {}

    private static function visible(mixed $value, int $limit, bool $multiline): bool
    {
        return is_string($value) && strlen($value) <= $limit && preg_match('/\S/u', $value)
            && !preg_match('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', $multiline ? str_replace("\n", '', $value) : $value);
    }

    public static function read(mixed $input): self
    {
        if (!$input instanceof stdClass || count((array) $input) !== 3
            || !is_string($input->id ?? null) || strlen($input->id) !== 36
            || !Uuid::isValid($input->id) || strtolower($input->id) !== $input->id
            || !self::visible($input->text ?? null, 8192, true) || !is_array($input->choices ?? null)
            || count($input->choices) < 2 || count($input->choices) > 9) throw Fault::invalid();
        $choices = [];
        foreach ($input->choices as $option) {
            if (!$option instanceof stdClass || count((array) $option) !== 2
                || !is_int($option->id ?? null) || $option->id < 1 || $option->id > 9
                || isset($choices[$option->id]) || !self::visible($option->label ?? null, 512, true)
                || preg_match('/\n(?!    \S)/u', $option->label)) {
                throw Fault::invalid();
            }
            $choices[$option->id] = ['id'=>$option->id, 'label'=>$option->label];
        }
        return new self($input->id, $input->text, array_values($choices));
    }

    public function content(): string
    {
        return json_encode(['text'=>$this->text, 'choices'=>$this->choices], JSON_THROW_ON_ERROR);
    }
}
