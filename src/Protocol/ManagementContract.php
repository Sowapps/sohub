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

    private const array CATCH_UP = ['type' => 'integer', 'minimum' => 1, 'maximum' => 10];
    private const array MODE = ['enum' => ['explicit', 'continuous', 'demand']];
    private const array DETAIL = ['enum' => ['final', 'dialogue', 'progress']];

    public static function input(Operation $op): array
    {
        if ($op === Operation::Observe) {
            return self::object(['contact_point_id' => self::ID, 'instance' => self::ID]);
        }
        if ($op === Operation::Inbox) {
            return self::object([], ['contact_point_id'=>self::ID, 'scope'=>['const'=>'all']])
                + ['oneOf'=>[['required'=>['contact_point_id']], ['required'=>['scope']]]];
        }
        if ($op === Operation::Preferences) {
            return self::object(['contact_point_id' => self::ID]);
        }
        if ($op === Operation::PairReview) {
            return self::object(['challenge_id' => self::ID]);
        }
        if (in_array($op, [Operation::Members, Operation::Tokens], true)) {
            return self::object([], ['cursor' => self::ID, 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100]]);
        }
        if ($op === Operation::Locks) {
            return self::object([]);
        }
        $fields = match ($op) {
            Operation::Configure => ['contact_point_id' => self::ID, 'mode' => self::MODE, 'detail' => self::DETAIL],
            Operation::Publish => ['contact_point_id' => self::ID, 'instance' => self::ID,
                'incomplete' => self::BOOL, 'snapshot' => self::BOOL,
                'events' => ['type' => 'array', 'maxItems' => 10, 'items' => self::object([
                    'id' => self::ID, 'category' => ['enum' => ['local', 'final', 'progress']],
                    'text' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 16384],
                ])]],
            Operation::Receive => ['delivery_id' => self::ID],
            Operation::PairStart => [],
            Operation::PairOffer => ['challenge_id' => self::ID, 'name' => self::NAME,
                'code' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64]],
            Operation::PairConfirm => ['challenge_id' => self::ID, 'candidate_id' => self::ID],
            Operation::IssueToken => self::TOKEN,
            Operation::WithdrawToken => ['token_id' => self::ID],
            Operation::Membership => ['actor_id' => self::ID, 'enabled' => self::BOOL],
            Operation::Role => ['actor_id' => self::ID, 'administrator' => self::BOOL],
            Operation::SetLocks => ['registration_closed' => self::BOOL, 'device_addition_closed' => self::BOOL],
            Operation::RemoveDevice => ['device_id' => self::ID],
            Operation::Activity => ['instance'=>self::ID,'contact_point_id'=>self::ID,'observed_at'=>self::TIME,
                'client'=>self::NAME,'state'=>['enum'=>['idle','working','thinking','permission','question','draft','paused','error','unknown']]],
            Operation::Register => ['instance' => self::ID, 'name' => self::NAME, 'valid_until' => self::TIME],
            Operation::End => ['instance' => self::ID, 'contact_point_id' => self::ID],
            Operation::Enroll => ['name' => self::NAME, 'valid_until' => self::TIME],
        };
        $request = ['request_id' => self::ID, 'expires_at' => self::TIME, 'input' => self::object($fields)];
        if ($op === Operation::Receive) {
            $request['input'] = self::object($fields, ['presentation'=>['enum'=>['deferred','opened']],
                'following'=>['type'=>'array','minItems'=>1,'maxItems'=>4,
                    'items'=>self::object(['delivery_id'=>self::ID,'expected_revision'=>self::REVISION])]]);
        }
        if ($op === Operation::Configure) {
            $request['input'] = self::object($fields, ['catch_up' => self::CATCH_UP]);
        }
        if ($op === Operation::Activity) {
            $request['input'] = self::object($fields, ['server'=>self::NAME,'project'=>self::NAME,'incident'=>self::ID,
                'permission_offer'=>['const'=>true],
                'queued_messages'=>['type'=>'array','items'=>self::ID,'minItems'=>1,'maxItems'=>32],
                'native_queue'=>['const'=>true], 'steer_blocked_message'=>self::ID,'steer_reason'=>['enum'=>['editor','queue','unsupported','unconfirmed']],
                'referenced_message'=>self::ID,'retrieved_message'=>self::ID,
                'started_message'=>self::ID,'withheld_message'=>self::ID]);
        }
        if ($op === Operation::Register) {
            $request['input'] = self::object($fields, [
                'thread_key' => ['type'=>'string','pattern'=>'^[0-9a-f]{64}$','maxLength'=>64],
                'queue_status'=>['const'=>true], 'withheld_status'=>['const'=>true],
                'steering' => ['const' => true], 'images' => ['const' => true], 'sharing' => ['const' => true], 'outbound' => ['const' => true]]);
        }
        if ($op === Operation::Enroll) {
            $request['input'] = self::object($fields, ['device_id' => self::ID, 'create_device' => ['const' => true], 'resume_contact'=>self::ID])
                + ['oneOf' => [['required' => ['device_id']], ['required' => ['create_device']]]];
        }
        if (in_array($op, [Operation::Configure, Operation::Publish, Operation::Receive, Operation::RemoveDevice, Operation::Membership, Operation::Role, Operation::SetLocks], true)) {
            $request['expected_revision'] = self::REVISION;
        }
        return self::object($request);
    }

    public static function output(Operation $op): array
    {
        $fields = ['id' => self::ID];
        if (in_array($op, [Operation::Preferences, Operation::Observe, Operation::Configure, Operation::Publish], true)) {
            $result = self::object($fields + ['mode' => self::MODE, 'detail' => self::DETAIL,
                'revision' => self::REVISION, 'incomplete' => self::BOOL], ['checked_at' => self::TIME, 'catch_up' => self::CATCH_UP]);
            return self::object(['result' => $result] + ($op->writes() ? ['request_id' => self::ID] : []));
        }
        if ($op === Operation::Inbox) {
            $item = self::object($fields + ['contact_point_id' => self::ID, 'message_id' => self::ID,
                'revision' => self::REVISION, 'text' => ['type' => 'string']], ['alert'=>['enum'=>['reply','message']]]);
            return self::object(['result' => self::object(['items' => ['type' => 'array', 'items' => $item, 'maxItems' => 20]],
                ['unopened'=>self::BOOL, 'receipt_limit'=>['const'=>5]])]);
        }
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
        if ($op === Operation::PairReview) {
            $device = self::object(['id' => self::ID, 'name' => ['type' => 'string']]);
            return self::object(['result' => self::object(['organization_id' => self::ID, 'source' => $device,
                'candidate' => $device])]);
        }
        $optional = [];
        if ($op === Operation::PairStart) {
            $optional['code'] = ['type' => 'string'];
        }
        if ($op === Operation::PairOffer) {
            $fields['accepted'] = self::BOOL;
        }
        if (in_array($op, [Operation::RemoveDevice, Operation::Membership], true)) {
            $fields['disconnected'] = self::BOOL;
        }
        if ($op === Operation::Register) {
            $fields['contact_point_id'] = self::ID;
            $optional['recipient_id'] = self::ID;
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
