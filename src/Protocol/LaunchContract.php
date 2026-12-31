<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Protocol;

final class LaunchContract
{
    private const array ID = ['type'=>'string','format'=>'uuid'];
    private const array NAME = ['type'=>'string','minLength'=>1,'maxLength'=>120];
    private const array REV = ['type'=>'integer','minimum'=>1,'maximum'=>2147483647];
    private const array TIME = ['type'=>'string','format'=>'date-time'];
    private const array STATE = ['enum'=>['recorded','running','waiting','stop_requested','stopped','failed','completed','unknown']];

    private static function fields(array $fields, ?array $required = null): array
    {
        return ['type'=>'object','properties'=>$fields,'required'=>$required ?? array_keys($fields),'additionalProperties'=>false];
    }

    public static function input(Operation $op): array
    {
        if ($op === Operation::Launches) {
            return self::fields(['run_id'=>self::ID,'cursor'=>self::NAME,'folder'=>self::NAME,'name'=>self::NAME,
                'author'=>self::NAME,'state'=>self::STATE,'date'=>self::NAME],[]);
        }
        $input = $op === Operation::Launch
            ? ['offer_id'=>self::ID,'revision'=>self::NAME,'kind'=>['enum'=>['documents','images','agent']]]
            : ['run_id'=>self::ID,'expected_revision'=>self::REV,'action'=>['enum'=>['yes','no','stop','retry']]];
        $required=array_keys($input);
        if ($op===Operation::Launch) $input['hidden_names']=['type'=>'boolean'];
        return self::fields(['request_id'=>self::ID,'expires_at'=>self::TIME,'input'=>self::fields($input,$required)]);
    }

    public static function output(Operation $op): array
    {
        $offer = ['id'=>self::ID,'revision'=>self::NAME,'folder'=>self::NAME,
            'group'=>self::NAME,'server'=>self::NAME,'available'=>['type'=>'boolean'],
            'scope'=>['enum'=>['target','group','network','all']]];
        $offer = self::fields($offer+['hidden_names'=>['type'=>'boolean'],'contract'=>['enum'=>['agent.start.v1']],
            'agent'=>self::NAME],array_keys($offer));
        $run = ['id'=>self::ID,'folder'=>self::NAME,'server'=>self::NAME,'author'=>self::NAME,
            'state'=>self::STATE,'created_at'=>self::TIME,'revision'=>self::REV,
            'kind'=>['enum'=>['documents','images','agent']],'percent'=>['type'=>'integer','minimum'=>0,'maximum'=>100],'retryable'=>['type'=>'boolean']];
        $items = ['type'=>'array','maxItems'=>32,'items'=>self::fields($run + [
            'question'=>self::NAME,'answer'=>['enum'=>['yes','no']],'hidden_names'=>['type'=>'boolean'],
            'agent'=>self::NAME]+($op===Operation::Launches ? ['ready_contact'=>self::ID] : []),array_keys($run))];
        if ($op->writes()) return self::fields(['request_id'=>self::ID,'result'=>self::fields(['items'=>$items])]);
        return self::fields(['result'=>self::fields(['offers'=>['type'=>'array','maxItems'=>64,'items'=>$offer],
            'items'=>$items,'lines'=>['type'=>'array','maxItems'=>20,'items'=>['type'=>'string','maxLength'=>256]],
            'next'=>self::NAME],['offers','items'])]);
    }
}
