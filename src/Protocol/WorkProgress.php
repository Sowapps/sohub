<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Protocol;

use stdClass;

final class WorkProgress
{
    public const array OPEN = ['running','waiting','blocked'];
    private const array STATES = [...self::OPEN,'completed','failed','cancelled'];
    private const array UUID = ['type'=>'string','format'=>'uuid'];
    private const array LINE = ['type'=>'string','minLength'=>1,'maxLength'=>120];
    private const array FIELDS = [
        'short'=>['enum'=>['start','update']],
        'title'=>self::LINE, 'label'=>self::LINE,
        'percent'=>['type'=>'integer','minimum'=>0,'maximum'=>100],
        'lot'=>[
            'type'=>'object','additionalProperties'=>false,'required'=>['id','name'],
            'properties'=>['id'=>self::UUID,'name'=>self::LINE,
                'position'=>['type'=>'integer','minimum'=>1,'maximum'=>12],
                'total'=>['type'=>'integer','minimum'=>1,'maximum'=>12],
                'phase'=>['enum'=>['Analyse','Conception','Développement','Recette','Review','Livraison','Ouverture','Blocage']],
                'state'=>['enum'=>self::STATES],
                'completed_lot_id'=>self::UUID],
            'description'=>'Repeat this UUID and display name for each report about the same lot within an operation.',
        ],
    ];

    public static function report(): array
    {
        return ['type'=>'object','properties'=>self::FIELDS + [
            'state'=>['enum'=>self::STATES],
        ],'required'=>['state'],'additionalProperties'=>false];
    }

    public static function ongoing(): array
    {
        return ['type'=>['object','null'],'properties'=>self::FIELDS + [
            'report_id'=>self::UUID,'reported_at'=>['type'=>'string','format'=>'date-time'],
            'id'=>self::UUID,'plan_id'=>self::UUID,'pending'=>['type'=>'boolean'],'state'=>['enum'=>['approved',...self::OPEN]],
        ],'required'=>['id','title','state'],'additionalProperties'=>false];
    }

    public static function authored(): array
    {
        $work = self::ongoing();
        $lot = self::FIELDS['lot'];
        unset($lot['properties']['completed_lot_id']);
        foreach (['report_id','reported_at'] as $key) $lot['properties'][$key] = $work['properties'][$key];
        $lot['required'] = array_keys($lot['properties']);
        $work['properties']['lots'] = ['type'=>'array','maxItems'=>12,'items'=>$lot];
        $work['properties']['reminders'] = ['type'=>'array','minItems'=>1,'maxItems'=>12,
            'uniqueItems'=>true,'items'=>self::UUID];
        array_push($work['required'],'lots','reported_at','report_id');
        return $work;
    }

    public static function check(stdClass $input): void
    {
        $report = $input->content->operation;
        if (isset($report->short) && (!isset($input->in_reply_to,$report->title) || isset($report->lot)
            || ($report->short==='start' && $report->state!=='running')
            || ($report->state==='completed' && ($report->percent ?? 100)!==100))) throw Fault::invalid();
        if (array_diff(array_keys((array)$input->content), ['type','version','text','operation'])
            || (!isset($input->in_reply_to) && (!isset($report->title)
                || !in_array($report->state,['running','waiting'],true)))) {
            throw Fault::invalid();
        }
        foreach ([$report->title ?? null, $report->label ?? null, $report->lot->name ?? null] as $line) {
            if ($line !== null && (!preg_match('/\S/u',$line) || preg_match('/[\p{C}\p{Zl}\p{Zp}]/u',$line))) {
                throw Fault::invalid();
            }
        }
        $lot = $report->lot ?? null;
        if ($lot && count((array)$lot)>2) {
            if (!isset($lot->position,$lot->total,$lot->phase,$lot->state,$report->percent)
                || $lot->position>$lot->total
                || ($report->label ?? null)!=="Lot $lot->position/$lot->total · $lot->phase"
                || ($lot->completed_lot_id ?? null)===$lot->id) throw Fault::invalid();
        }
    }
}
