<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Protocol;

use stdClass;

// Closed parameters and a single bounded plain-text result across both transports.
final class ActionContract
{
    private const array UUID = ['type'=>'string','format'=>'uuid'];
    private const array REVISION = ['type'=>'integer','minimum'=>1,'maximum'=>2147483647];
    private const array TIME = ['type'=>'string','format'=>'date-time','pattern'=>'Z$'];
    private const array KEY = ['type'=>'string','minLength'=>1,'maxLength'=>32];
    private const array TITLE = ['type'=>'string','minLength'=>1,'maxLength'=>80];
    private const array DETAIL = ['type'=>'string','minLength'=>1,'maxLength'=>400];
    private const array RESULT = ['type'=>'string','minLength'=>1,'maxLength'=>4096];
    private const array UPDATES = ['running','question','completed','failed','cancelled','unknown'];

    private static function object(array $fields, ?array $required = null): array
    {
        return ['type'=>'object','properties'=>$fields,'required'=>$required ?? array_keys($fields),'additionalProperties'=>false];
    }

    private static function description(): array
    {
        return ['title'=>self::TITLE,'description'=>self::DETAIL,'cancellable'=>['type'=>'boolean']];
    }

    private static function presentation(): array
    {
        return ['icon'=>['type'=>'string','enum'=>MessageTree::ICONS],
            'display'=>['type'=>'string','enum'=>['icon','icon_text']]];
    }

    public static function notice(): array
    {
        return self::object(['id'=>self::UUID,'title'=>self::TITLE,'version'=>self::REVISION,'expires_at'=>self::TIME,
            'state'=>['enum'=>['recorded','answered','cancel_requested','question','completed','cancelled','failed','unknown']]]);
    }

    public static function input(Operation $op): array
    {
        $target = ['contact_point_id'=>self::UUID];
        $task = ['task_id'=>self::UUID];
        $answers = ['answers'=>Form::answersSchema()];
        if (!$op->writes()) {
            $filter = $op === Operation::Actions ? $target : [];
            return self::object($filter + $task + ['action_id'=>self::UUID,'cursor'=>self::UUID]
                + ($filter ? ['original_request_id'=>self::UUID] : ['message_id'=>self::UUID,
                    'work'=>['const'=>true,'description'=>'Recover this session’s open work and parallel lots only.'],
                    'guides'=>['const'=>true,'description'=>'Read adopted plan and night guides only. No task or authority.']]),
                array_keys($filter));
        }
        $input = match ($op) {
            Operation::Declare => self::object(['key'=>self::KEY,'version'=>self::REVISION,'withdraw'=>['const'=>true],
                'form'=>Form::schema()] + self::description() + self::presentation(), ['key','version']),
            Operation::Execute => self::object($target + ['action_id'=>self::UUID,'version'=>self::REVISION] + $answers,
                ['contact_point_id','action_id','version']),
            Operation::Respond => self::object($target + $task + ['cancel'=>['const'=>true]] + $answers,
                ['contact_point_id','task_id']) + ['oneOf'=>[['required'=>['cancel']],['required'=>['answers']]]],
            Operation::UpdateTask => self::object($task + ['message_id'=>self::UUID,'state'=>['enum'=>self::UPDATES],
                'form'=>Form::schema(),'detail'=>self::DETAIL,'result'=>self::RESULT], ['task_id','state']),
        };
        $write = ['request_id'=>self::UUID,'expires_at'=>self::TIME,'input'=>$input];
        if ($op !== Operation::Declare) $write['expected_revision'] = self::REVISION;
        return self::object($write);
    }

    public static function output(Operation $op): array
    {
        $base = ['id'=>self::UUID,'revision'=>self::REVISION,'key'=>self::KEY,'version'=>self::REVISION];
        $summary = $base + ['action_id'=>self::UUID,'title'=>self::TITLE,'created_at'=>self::TIME,'expires_at'=>self::TIME,
            'cancellable'=>['type'=>'boolean'],'state'=>['enum'=>[...self::UPDATES,'recorded','answered','cancel_requested','expired','superseded']]];
        if ($op === Operation::Declare) {
            $result = self::object($base + ['withdrawn'=>['type'=>'boolean']]);
        } elseif ($op->writes()) {
            $result = self::object($summary + ['claimed'=>['const'=>true]], array_keys($summary));
        } else {
            $descriptor = $base + self::description();
            $files = ['type'=>'array','minItems'=>1,'maxItems'=>128,'items'=>self::UUID];
            $task = $summary + [
                'message_id'=>self::UUID,'input_files'=>$files,'answer_files'=>$files,
                'detail'=>self::DETAIL,'result'=>self::RESULT,'form'=>Form::schema(),
                'parameters'=>Form::answersSchema(),'answers'=>Form::answersSchema(),
                'input_text'=>['type'=>'string','maxLength'=>8192],'answer_text'=>['type'=>'string','maxLength'=>8192],
            ];
            $result = self::object([
                'actions'=>['type'=>'array','maxItems'=>32,
                    'items'=>self::object($descriptor + self::presentation() + ['form'=>Form::schema()],array_keys($descriptor))],
                'items'=>['type'=>'array','maxItems'=>25,'items'=>self::object($task,array_keys($summary))],
                'next_cursor'=>self::UUID,
            ] + ($op === Operation::Actions ? ['preview_task'=>self::object($summary),'preview'=>self::object([
                'task_id'=>self::UUID,'message_id'=>self::UUID,'created_at'=>self::TIME,'form'=>Form::schema(),
            ])] : ['work'=>WorkProgress::authored(),'guides'=>['type'=>'array','maxItems'=>2,'items'=>self::object([
                'module'=>['enum'=>['plans','night']],'version'=>self::REVISION,
                'text'=>self::object(['en'=>['type'=>'string'],'fr'=>['type'=>'string']]),
            ])]]), ['actions','items']);
        }
        return self::object(['result'=>$result] + ($op->writes() ? ['request_id'=>self::UUID] : []));
    }

    public static function check(Operation $op, stdClass $write): void
    {
        if (!$op->writes()) {
            if ((isset($write->guides) || isset($write->work)) && count((array)$write)!==1) throw Fault::invalid();
            if (isset($write->message_id) && !isset($write->task_id)) throw Fault::invalid();
            if (count(array_intersect(['action_id','task_id','cursor','original_request_id'],array_keys((array)$write))) > 1) throw Fault::invalid();
            return;
        }
        $input = $write->input;
        if ($op === Operation::Declare) {
            if (!preg_match('/^[a-z][a-z0-9_-]*$/D',$input->key)) throw Fault::invalid();
            if (isset($input->withdraw)) {
                if (count((array)$input) !== 3) throw Fault::invalid();
            } elseif (!isset($input->title,$input->description,$input->cancellable)
                || (($input->display ?? null) === 'icon' && !isset($input->icon))) {
                throw Fault::invalid();
            }
        }
        if ($op === Operation::UpdateTask) {
            $final = !in_array($input->state,['running','question'],true);
            if (($input->state === 'question') !== isset($input->form) || $final !== isset($input->result)
                || ($final && isset($input->detail))) throw Fault::invalid();
        }
        foreach (['detail','title','description','result'] as $name) {
            if (!isset($input->$name)) continue;
            Contract::text($input->$name);
            if ($name !== 'result' && preg_match('/[\p{C}\p{Zl}\p{Zp}]/u',$input->$name)) throw Fault::invalid();
        }
        if (isset($input->form)) {
            Form::definition($input->form);
            foreach ($input->form as $field) {
                if (isset($field->plan) || isset($field->action)) throw Fault::invalid();
            }
        }
    }
}
