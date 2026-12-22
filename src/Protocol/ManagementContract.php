<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Protocol;

final class ManagementContract
{
    private const array ID = ['type' => 'string', 'format' => 'uuid'];
    private const array TIME = ['type' => 'string', 'format' => 'date-time', 'pattern' => 'Z$'];
    private const array REVISION = ['type' => 'integer', 'minimum' => 1];
    private const array BOOL = ['enum' => [true, false]];
    private const array NAME = ['type' => 'string', 'minLength' => 1, 'maxLength' => 100];

    public static function input(Operation $op): array
    {
        $fields = match ($op) {
            Operation::RemoveDevice => ['device_id' => self::ID],
            Operation::Register => ['instance' => self::ID, 'name' => self::NAME, 'valid_until' => self::TIME],
            Operation::End => ['instance' => self::ID, 'contact_point_id' => self::ID],
            Operation::Enroll => ['device_id' => self::ID, 'name' => self::NAME, 'valid_until' => self::TIME],
        };
        $request = ['request_id' => self::ID, 'expires_at' => self::TIME, 'input' => self::object($fields)];
        if (in_array($op, [Operation::RemoveDevice], true)) {
            $request['expected_revision'] = self::REVISION;
        }
        return self::object($request);
    }

    public static function output(Operation $op): array
    {
        $fields = ['id' => self::ID];
        $optional = [];
        if ($op === Operation::RemoveDevice) {
            $fields['disconnected'] = self::BOOL;
        }
        if ($op === Operation::Register) {
            $fields['contact_point_id'] = self::ID;
        }
        if (in_array($op, [Operation::Enroll, Operation::Register], true)) {
            $fields['valid_until'] = self::TIME;
            $optional['credential'] = ['type' => 'string'];
        }
        return self::object(['request_id' => self::ID, 'result' => self::object($fields, $optional)]);
    }

    private static function object(array $fields, array $optional = []): array
    {
        return ['type' => 'object', 'properties' => $fields + $optional,
            'required' => array_keys($fields), 'additionalProperties' => false];
    }
}
