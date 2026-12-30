<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Protocol;

// Only the authenticated host link may use these operations.
final class DeliveryContract
{
    private const array UUID = ['type' => 'string', 'format' => 'uuid'];
    private const array TIME = ['type' => 'string', 'format' => 'date-time', 'pattern' => 'Z$'];
    private const array REVISION = ['type' => 'integer', 'minimum' => 1];

    public static function input(Operation $op): array
    {
        if ($op === Operation::Poll) {
            return self::object([
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 25],
                'cursor' => self::UUID, 'hub_queue'=>self::UUID, 'native_queue'=>self::UUID,
            ], []);
        }
        $input = ['delivery_id' => self::UUID];
        if ($op === Operation::Dispatch) {
            $input['instance'] = self::UUID;
        } else {
            $input['attempt_id'] = self::UUID;
            $input['evidence'] = ['enum' => ['deferred', 'transmitted', 'failed', 'unknown']];
        }
        return self::object([
            'request_id' => self::UUID, 'expires_at' => self::TIME,
            'expected_revision' => self::REVISION, 'input' => self::object($input + ($op===Operation::Dispatch
                ? ['native_queue'=>['const'=>true], 'batch_limit'=>['type'=>'integer','minimum'=>1,'maximum'=>5],
                   'batch_replies'=>['const'=>true], 'paired_author'=>['const'=>true]] : []),array_keys($input)),
        ]);
    }

    public static function output(Operation $op): array
    {
        $delivery = ['id' => self::UUID, 'revision' => self::REVISION];
        $routing = ['instance' => self::UUID, 'contact_point_id' => self::UUID];
        if ($op === Operation::Poll) {
            $summary = $delivery + $routing + ['expires_at' => self::TIME];
            $item = self::object($summary + ['native_queue'=>['const'=>true], 'guide_at' => self::TIME,
                'steer_message'=>self::UUID, 'batch_limit'=>['const'=>5], 'batch_replies'=>['const'=>true]], array_keys($summary));
            return self::object(['result' => self::object([
                'items' => ['type' => 'array', 'items' => $item, 'maxItems' => 100],
                'next_cursor' => self::UUID, 'steer_message'=>self::UUID,
            ], ['items'])]);
        }
        $reference = $delivery + ['attempt_id' => self::UUID];
        $result = $reference + ['state' => ['type' => 'string']];
        if ($op === Operation::Dispatch) {
            $fields = $routing + [
                'message_id' => self::UUID, 'channel' => ['type' => 'string'],
                'operation' => ['const' => 'messages.send'], 'version' => ['const' => 1],
                'submit_before' => self::TIME,
                'content' => Operation::Send->input()['properties']['input']['properties']['content'],
            ];
            $reply = self::object(['id'=>self::UUID, 'excerpt'=>['type'=>'string','maxLength'=>73]], ['id']);
            $member = $reference + $fields;
            $following = ['type'=>'array', 'minItems'=>1, 'maxItems'=>4,
                'items'=>self::object($member + ['reply_context'=>$reply], array_keys($member))];
            $author = self::object(['id'=>self::UUID, 'name'=>['type'=>'string']]);
            $result = self::object($result + $fields + ['reply_context'=>$reply,'following'=>$following,
                'paired_author'=>$author], array_keys($reference)) + [
                'oneOf' => [['required' => ['state']], ['required' => array_keys($fields)]],
            ];
        } else {
            $result = self::object($result);
        }
        return self::object(['request_id' => self::UUID, 'result' => $result]);
    }

    private static function object(array $fields, ?array $required = null): array
    {
        return [
            'type' => 'object', 'properties' => $fields, 'required' => $required ?? array_keys($fields),
            'additionalProperties' => false,
        ];
    }
}
