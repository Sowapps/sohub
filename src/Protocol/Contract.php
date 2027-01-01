<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Protocol;

use DateTimeImmutable;
use stdClass;
use Symfony\Component\Uid\Uuid;

final class Contract
{
    public static function input(Operation $operation, stdClass $input): void
    {
        self::validate($operation->input(), $input);
        if ($operation->action()) ActionContract::check($operation, $input);
        if ($operation === Operation::History && (isset($input->category) || isset($input->message_id))
            && !isset($input->contact_point_id)) {
            throw Fault::invalid();
        }
        if ($operation === Operation::History && isset($input->message_id, $input->cursor)) throw Fault::invalid();
        if ($operation === Operation::Register && isset($input->input->thread_key)
            && !preg_match('/^[0-9a-f]{64}$/D', $input->input->thread_key)) {
            throw Fault::invalid();
        }
        if ($operation === Operation::React) Reaction::check($input->input);
        if ($operation === Operation::Send) {
            self::text($input->input->content->text);
            $content = $input->input->content;
            if ((isset($content->dictation) || isset($content->documents)) && array_diff(array_keys((array)$content),
                ['type','version','text','timing','images','dictation','documents'])) throw Fault::invalid();
            if (isset($content->documents)) Document::check($content);
            if (isset($input->input->content->tree)) MessageTree::check($input->input->content);
            if (isset($input->input->content->operation)) WorkProgress::check($input->input);
            Form::check($input->input);
        }
        if ($operation === Operation::Peers) {
            $selectors = array_intersect(['paged', 'before_id', 'message_id'], array_keys((array) $input));
            if (isset($input->dialogue_id, $input->notices) || count($selectors) > 1
                || (($selectors || isset($input->receipts)) && !isset($input->dialogue_id))) {
                throw Fault::invalid();
            }
        }
        if ($operation === Operation::PeerSend) {
            self::text($input->input->text);
            if (strlen($input->input->text) > 8192) {
                throw Fault::invalid();
            }
        }
    }

    // The operator's web action on agent dialogues. It is not an agent operation.
    public static function dialogue(stdClass $input): void
    {
        $action = $input->action ?? null;
        $ids = match ($action) {
            'allow' => ['first', 'second'],
            'allow_assistant' => ['first','second','revision'],
            'revoke', 'read' => ['dialogue_id'],
            default => throw Fault::invalid(),
        };
        self::validate([
            'type' => 'object',
            'properties' => ['action' => ['const' => $action]]
                + array_fill_keys($ids, ['type' => 'string', 'format' => 'uuid'])
                + ($action === 'read' ? ['paged' => ['const' => true], 'before_id' => ['type' => 'string', 'format' => 'uuid']] : []),
            'required' => ['action', ...$ids],
        ], $input);
    }

    public static function text(string $text): void
    {
        if (strlen($text) > 16384 || !preg_match('/\S/u', $text)
            || preg_match('/[\x00-\x08\x0B-\x1F\x7F-\x9F]/u', $text)) {
            throw Fault::invalid();
        }
    }

    public static function output(Operation $operation, array $response): void
    {
        self::response($operation, $response, false);
    }

    // Clients tolerate optional descriptive fields in a compatible major.
    // Producers still validate their own complete output against the declaration.
    public static function received(Operation $operation, array|stdClass $response): void
    {
        self::response($operation, $response, true);
    }

    private static function response(Operation $operation, array|stdClass $response, bool $reader): void
    {
        try {
            if (is_array($response)) {
                $wire = json_encode($response, JSON_THROW_ON_ERROR);
                $response = json_decode($wire, flags: JSON_THROW_ON_ERROR);
            }
            self::validate($operation->output(), $response, $reader);
        } catch (Fault | \JsonException $error) {
            throw new \UnexpectedValueException('Invalid operation result.', previous: $error);
        }
    }

    // Validate a standalone domain value with the same closed rules as a write.
    public static function declaration(array $schema, mixed $value): void
    {
        self::validate($schema, $value);
    }

    // Only the closed set of contract keywords used by the built-in operations.
    private static function validate(array $schema, mixed $value, bool $reader = false): void
    {
        if (isset($schema['enum'])) {
            if (!in_array($value, $schema['enum'], true)) {
                throw Fault::invalid();
            }
            return;
        }
        if (array_key_exists('const', $schema)) {
            if ($schema['const'] !== $value) {
                throw Fault::invalid();
            }
            return;
        }
        if ($schema['type'] === 'array') {
            if (!is_array($value) || count($value) < ($schema['minItems'] ?? 0)
                || count($value) > ($schema['maxItems'] ?? PHP_INT_MAX)) {
                throw Fault::invalid();
            }
            foreach ($value as $element) {
                self::validate($schema['items'], $element, $reader);
            }
            return;
        }
        if ($schema['type'] === ['object','null'] && $value === null) return;
        if ($schema['type'] === 'object' || $schema['type'] === ['object','null']) {
            if (!$value instanceof stdClass) {
                throw Fault::invalid();
            }
            $keys = array_keys((array) $value);
            if (array_diff($schema['required'], $keys) || (!$reader && array_diff($keys, array_keys($schema['properties'])))) {
                throw Fault::invalid();
            }
            if (isset($schema['oneOf'])) {
                $matches = array_filter($schema['oneOf'], fn ($s) => !array_diff($s['required'], $keys));
                if (count($matches) !== 1) {
                    throw Fault::invalid();
                }
            }
            foreach ($value as $key => $field) {
                if (isset($schema['properties'][$key])) {
                    self::validate($schema['properties'][$key], $field, $reader);
                }
            }
            return;
        }
        if ($schema['type'] === 'boolean') {
            if (!is_bool($value)) {
                throw Fault::invalid();
            }
            return;
        }
        if ($schema['type'] === 'integer') {
            if (!is_int($value) || $value < $schema['minimum'] || $value > ($schema['maximum'] ?? PHP_INT_MAX)) {
                throw Fault::invalid();
            }
            return;
        }
        if ($schema['type'] !== 'string' || !is_string($value) || str_contains($value, "\0")
            || !mb_check_encoding($value, 'UTF-8')
            || mb_strlen($value, 'UTF-8') < ($schema['minLength'] ?? 0)
            || mb_strlen($value, 'UTF-8') > ($schema['maxLength'] ?? PHP_INT_MAX)) {
            throw Fault::invalid();
        }
        if (($schema['format'] ?? '') === 'uuid'
            && (!Uuid::isValid($value) || $value !== strtolower($value) || strlen($value) !== 36)) {
            throw Fault::invalid();
        }
        if (($schema['format'] ?? '') === 'date-time') {
            $format = 'Y-m-d\TH:i:s\Z';
            $time = DateTimeImmutable::createFromFormat('!'.$format, $value, new \DateTimeZone('UTC'));
            if (!$time || $time->format($format) !== $value || $time->format('Y') === '0000') {
                throw Fault::invalid();
            }
        }
    }
}
