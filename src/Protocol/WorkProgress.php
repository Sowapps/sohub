<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Protocol;

use stdClass;

final class WorkProgress
{
    private const array LINE = ['type'=>'string','minLength'=>1,'maxLength'=>120];
    private const array FIELDS = [
        'title'=>self::LINE, 'label'=>self::LINE,
        'percent'=>['type'=>'integer','minimum'=>0,'maximum'=>100],
    ];

    public static function report(): array
    {
        return ['type'=>'object','properties'=>self::FIELDS + [
            'state'=>['enum'=>['running','waiting','completed','failed','cancelled']],
        ],'required'=>['state'],'additionalProperties'=>false];
    }

    public static function ongoing(): array
    {
        $uuid = ['type'=>'string','format'=>'uuid'];
        return ['type'=>['object','null'],'properties'=>self::FIELDS + [
            'report_id'=>$uuid,'reported_at'=>['type'=>'string','format'=>'date-time'],
            'id'=>$uuid,'plan_id'=>$uuid,'pending'=>['type'=>'boolean'],'state'=>['enum'=>['approved','running','waiting']],
        ],'required'=>['id','title','state'],'additionalProperties'=>false];
    }

    public static function check(stdClass $input): void
    {
        $report = $input->content->operation;
        if (array_diff(array_keys((array)$input->content), ['type','version','text','operation'])
            || (!isset($input->in_reply_to) && (!isset($report->title)
                || !in_array($report->state,['running','waiting'],true)))) {
            throw Fault::invalid();
        }
        foreach ([$report->title ?? null, $report->label ?? null] as $line) {
            if ($line !== null && (!preg_match('/\S/u',$line) || preg_match('/[\p{C}\p{Zl}\p{Zp}]/u',$line))) {
                throw Fault::invalid();
            }
        }
    }
}
