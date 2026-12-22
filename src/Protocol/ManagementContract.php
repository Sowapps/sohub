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

    private const array TOKEN = [
        'name' => self::NAME, 'valid_until' => self::TIME,
        'audience' => ['enum' => ['api', 'mcp']],
        'operation' => ['enum' => [Operation::Devices->value, Operation::Contacts->value]],
        'targets' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 100, 'items' => self::ID],
    ];

    public static function input(Operation $op): array
    {
        if (in_array($op, [Operation::Members, Operation::Tokens], true)) {
            return self::object([], ['cursor' => self::ID, 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100]]);
        }
        if ($op === Operation::Locks) {
            return self::object([]);
        }
        $fields = match ($op) {
            Operation::IssueToken => self::TOKEN,
            Operation::WithdrawToken => ['token_id' => self::ID],
            Operation::Membership => ['actor_id' => self::ID, 'enabled' => self::BOOL],
            Operation::Role => ['actor_id' => self::ID, 'administrator' => self::BOOL],
            Operation::SetLocks => ['registration_closed' => self::BOOL, 'device_addition_closed' => self::BOOL],
            Operation::RemoveDevice => ['device_id' => self::ID],
            Operation::Register => ['instance' => self::ID, 'name' => self::NAME, 'valid_until' => self::TIME],
            Operation::End => ['instance' => self::ID, 'contact_point_id' => self::ID],
            Operation::Enroll => ['device_id' => self::ID, 'name' => self::NAME, 'valid_until' => self::TIME],
        };
        $request = ['request_id' => self::ID, 'expires_at' => self::TIME, 'input' => self::object($fields)];
        if (in_array($op, [Operation::RemoveDevice, Operation::Membership, Operation::Role, Operation::SetLocks], true)) {
            $request['expected_revision'] = self::REVISION;
        }
        return self::object($request);
    }

    public static function output(Operation $op): array
    {
        $fields = ['id' => self::ID];
        if ($op === Operation::Tokens) {
            $token = self::object($fields + self::TOKEN, ['last_used_at' => self::TIME]);
            return self::object(['result' => self::object(['items' => ['type' => 'array', 'items' => $token,
                'maxItems' => 100]], ['next_cursor' => self::ID])]);
        }
        if ($op === Operation::Members) {
            $member = self::object($fields + ['revision' => self::REVISION, 'enabled' => self::BOOL,
                'administrator' => self::BOOL, 'self' => self::BOOL]);
            return self::object(['result' => self::object(['items' => ['type' => 'array', 'items' => $member,
                'maxItems' => 100]], ['next_cursor' => self::ID])]);
        }
        if ($op === Operation::Locks) {
            return self::object(['result' => self::object($fields + ['revision' => self::REVISION,
                'registration_closed' => self::BOOL, 'device_addition_closed' => self::BOOL])]);
        }
        $optional = [];
        if (in_array($op, [Operation::RemoveDevice, Operation::Membership], true)) {
            $fields['disconnected'] = self::BOOL;
        }
        if ($op === Operation::Register) {
            $fields['contact_point_id'] = self::ID;
        }
        if (in_array($op, [Operation::Enroll, Operation::Register, Operation::IssueToken], true)) {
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
