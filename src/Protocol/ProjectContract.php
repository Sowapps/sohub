<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Protocol;

final class ProjectContract
{
    public const string ACTION = 'trial.switch.v1';
    private const array UUID = ['type'=>'string','format'=>'uuid'];
    private const array TIME = ['type'=>'string','format'=>'date-time','pattern'=>'Z$'];
    private const array NAME = ['type'=>'string','minLength'=>1,'maxLength'=>100];

    private static function fields(array $required, array $optional=[]): array
    {
        return ['type'=>'object','properties'=>$required+$optional,
            'required'=>array_keys($required),'additionalProperties'=>false];
    }

    public static function input(Operation $op): array
    {
        if ($op===Operation::Projects) return self::fields([],['cursor'=>self::UUID]);
        return self::fields([
            'request_id'=>self::UUID,'expires_at'=>self::TIME,
            'expected_revision'=>['type'=>'integer','minimum'=>0,'maximum'=>1],
            'input'=>self::fields(['project_id'=>self::UUID,'trial_id'=>self::UUID,
                'action'=>['const'=>self::ACTION],'enabled'=>['type'=>'boolean']]),
        ]);
    }

    public static function output(Operation $op): array
    {
        $state = ['id'=>self::UUID,'revision'=>['type'=>'integer','minimum'=>0,'maximum'=>2],
            'enabled'=>['type'=>'boolean']];
        if ($op===Operation::ProjectTrial) {
            return self::fields(['result'=>self::fields($state),'request_id'=>self::UUID]);
        }
        $service = self::fields(['name'=>self::NAME,
            'state'=>['enum'=>['available','degraded','unavailable','unknown']],'observed_at'=>self::TIME]);
        $project = self::fields([
            'id'=>self::UUID,'name'=>self::NAME,'expires_at'=>self::TIME,
            'services'=>['type'=>'array','items'=>$service,'maxItems'=>32],
        ],['trial'=>self::fields($state+['action'=>['const'=>self::ACTION],'expires_at'=>self::TIME])]);
        return self::fields(['result'=>self::fields([
            'items'=>['type'=>'array','items'=>$project,'maxItems'=>25],
        ],['next_cursor'=>self::UUID])]);
    }
}
