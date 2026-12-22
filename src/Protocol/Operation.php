<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Protocol;

enum Operation: string
{
    case Devices = 'devices.list';
    case Contacts = 'contacts.list';
    case Send = 'messages.send';
    case History = 'messages.list';
    case Message = 'messages.get';

    case Poll = 'deliveries.poll';
    case Dispatch = 'deliveries.dispatch';
    case Acknowledge = 'deliveries.ack';

    public function hostOnly(): bool
    {
        return in_array($this, [self::Poll, self::Dispatch, self::Acknowledge], true);
    }

    public function path(): string
    {
        return '/api/v1/'.$this->value.'.v1';
    }

    public function tool(): string
    {
        return 'sohub_1_'.str_replace('.', '_', $this->value).'_v1';
    }

    public function writes(): bool
    {
        return in_array($this, [self::Send, self::Dispatch, self::Acknowledge], true);
    }

    public function input(): array
    {
        if ($this->hostOnly()) {
            return DeliveryContract::input($this);
        }
        $uuid = ['type' => 'string', 'format' => 'uuid'];
        return match ($this) {
            self::Devices, self::Contacts, self::History => self::object([
                'query' => ['type' => 'string', 'maxLength' => 256],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 25],
                'cursor' => $uuid,
            ] + ($this === self::History ? ['conversation_id' => $uuid] : [])),
            self::Message => self::object(['message_id' => $uuid, 'original_request_id' => $uuid])
                + ['oneOf' => [['required' => ['message_id']], ['required' => ['original_request_id']]]],
            self::Send => self::object([
                'request_id' => $uuid,
                'expires_at' => ['type' => 'string', 'format' => 'date-time', 'pattern' => 'Z$'],
                'input' => self::object([
                    'target' => self::object([
                        'kind' => ['const' => 'contact_point'],
                        'id' => $uuid,
                    ], ['kind', 'id']),
                    'in_reply_to' => $uuid,
                    'content' => self::object([
                        'type' => ['const' => 'text'],
                        'version' => ['const' => 1],
                        'text' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 16384,
                            'description' => 'Nonblank plain text, at most 16384 UTF-8 bytes.'],
                    ], ['type', 'version', 'text']),
                ], ['content']) + ['oneOf' => [['required' => ['target']], ['required' => ['in_reply_to']]]],
            ], ['request_id', 'expires_at', 'input']),
        };
    }

    public function output(): array
    {
        if ($this->hostOnly()) {
            return DeliveryContract::output($this);
        }
        $uuid = ['type' => 'string', 'format' => 'uuid'];
        $revision = ['type' => 'integer', 'minimum' => 1];
        $string = ['type' => 'string'];
        $time = ['type' => 'string', 'format' => 'date-time', 'pattern' => 'Z$'];
        $object = ['id' => $uuid, 'revision' => $revision];
        if ($this === self::Devices || $this === self::Contacts) {
            $fields = $object + ['name' => $string];
            if ($this === self::Devices) {
                $fields['owner_kind'] = ['enum' => ['person', 'organization']];
            } else {
                $fields['capabilities'] = ['type' => 'array', 'items' => $string];
                $fields['availability'] = $string;
            }
            $required = array_keys($fields);
            if ($this === self::Contacts) {
                $fields['observed_at'] = $time;
            }
            $result = self::object([
                'items' => ['type' => 'array', 'items' => self::object($fields, $required), 'maxItems' => 100],
                'next_cursor' => $uuid,
            ], ['items']);
        } else {
            $delivery = self::object($object + ['state' => ['enum' => [
                'recorded', 'transmitted', 'received', 'read', 'expired', 'rejected', 'failed', 'unknown',
            ]]], ['id', 'revision', 'state']);
            $fields = $object + [
                'conversation_id' => $uuid, 'state' => ['const' => 'recorded'], 'expires_at' => $time,
                'deliveries' => ['type' => 'array', 'items' => $delivery, 'minItems' => 1, 'maxItems' => 1],
            ];
            $required = array_keys($fields);
            $fields['in_reply_to'] = $uuid;
            if ($this === self::History) {
                $fields['contact_point_id'] = $uuid;
                $fields['direction'] = ['enum' => ['incoming', 'outgoing']];
                $fields['created_at'] = $time;
                array_push($required, 'contact_point_id', 'direction', 'created_at');
            }
            if ($this === self::Message || $this === self::History) {
                $fields['content'] = self::Send->input()['properties']['input']['properties']['content'];
                $fields['channel'] = $string;
            }
            $result = self::object($fields, $required);
            if ($this === self::History) {
                $result = self::object([
                    'items' => ['type' => 'array', 'items' => $result, 'maxItems' => 100],
                    'next_cursor' => $uuid,
                ], ['items']);
            }
        }
        $envelope = ['result' => $result];
        if ($this->writes()) {
            $envelope['request_id'] = $uuid;
        }
        return self::object($envelope, array_keys($envelope));
    }

    private static function object(array $properties, array $required = []): array
    {
        return [
            'type' => 'object',
            'properties' => $properties,
            'required' => $required,
            'additionalProperties' => false,
        ];
    }
}
