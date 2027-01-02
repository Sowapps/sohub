<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

use Psr\Clock\ClockInterface;
use Sowapps\SoHub\Protocol\{Contract, Fault, Form, Operation};
use stdClass;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Uid\Uuid;

final readonly class Actions
{
    public function __construct(private ActionStore $store, private Mailbox $mailbox, private ClockInterface $clock = new Clock()) {}

    public function call(Context $caller, Operation $operation, stdClass $write): Outcome
    {
        $agent = $operation->sessionOnly();
        $contact = $agent ? $caller->source : ($write->input ?? $write)->contact_point_id;
        $pair = $this->store->binding($caller,$contact,$agent,$operation->writes());
        if (!$operation->writes()) return new Outcome($this->read($caller,$pair,$write,$agent));

        $intent = hash('sha256',$operation->value.Form::canon($write));
        $prior = $this->store->receipt($caller->source,$write->request_id,$intent);
        if ($prior) return new Outcome($prior,$write->request_id);
        $ttl = strtotime($write->expires_at) - $this->clock->now()->getTimestamp();
        if ($ttl <= 0) throw new Fault('expired',410,'The request has expired.');
        if ($ttl > 86400) throw Fault::invalid();
        $claimed = false;
        $result = match ($operation) {
            Operation::Declare => $this->declare($pair,$write->input),
            Operation::Execute => $this->start($caller,$pair,$write),
            Operation::Respond, Operation::UpdateTask => $this->change($caller,$pair,$write,$agent,$claimed),
        };
        $this->store->remember($caller->source,$write->request_id,$intent,$result);
        // Even a retry of the very same claim must never authorize work twice.
        if ($claimed) $result['claimed'] = true;
        return new Outcome($result,$write->request_id,true);
    }

    private function read(Context $caller, array $pair, stdClass $query, bool $agent): array
    {
        $out = ['actions'=>[],'items'=>[]];
        if ($agent && isset($query->work)) {
            return $out + ['work'=>$this->store->authoredWork($caller,$pair)];
        }
        if ($agent && isset($query->guides)) {
            $versions = $this->store->guideVersions($pair,['plans','night']);
            return $out + ['guides'=>SowappsGuides::selected($versions)];
        }
        if (isset($query->original_request_id)) {
            $query = (object) ['task_id'=>$this->store->taskId($pair['source'],$query->original_request_id)];
        }
        if (!isset($query->task_id) && !isset($query->cursor)) {
            foreach ($this->store->declarations($pair,$query->action_id ?? null) as $action) {
                $definition = $action['definition'] ?? throw Fault::hidden();
                unset($action['definition']);
                if (!isset($query->action_id)) unset($definition->form);
                $out['actions'][] = $action + (array)$definition;
            }
        }
        if (isset($query->action_id)) {
            $selected = $out['actions'][0] ?? throw Fault::hidden();
            if ($agent) return $out;
            $tasks = $this->store->tasks($pair,action:$selected);
        } else {
            $tasks = $this->store->tasks($pair,$query->task_id ?? null,$query->cursor ?? null);
        }
        if (isset($query->task_id) && !$tasks) throw Fault::hidden();
        if (count($tasks)>25) {
            array_pop($tasks);
            $out['next_cursor'] = end($tasks)['id'];
        }
        foreach ($tasks as $task) {
            if (isset($query->message_id) && $query->message_id !== $task['message_id']) throw Fault::hidden();
            $task['data']['state'] = TaskState::observe($task,$this->clock->now()->getTimestamp());
            unset($task['data']['delivered_parent']);
            $detail = isset($query->task_id);
            if ($agent && $detail && !TaskState::delivered($task)) {
                // A waiting or withdrawn phone input cannot be recovered through a second channel.
                $detail = false;
            }
            if (!$agent && ($detail || isset($selected)) && $task['current']
                && in_array(Operation::Message,$caller->operations,true)) {
                $out += $this->preview($caller,$pair,$task,$selected ?? null);
            }
            $out['items'][] = self::summary($task) + ($detail ? $task['data'] : [])
                + ($agent && $detail ? ['message_id'=>$task['message_id']] : []);
        }
        return $out;
    }

    private function preview(Context $caller, array $pair, array $latest, ?array $action): array
    {
        $task = $latest;
        if ($latest['data']['state'] !== 'completed') {
            // Only an action read may recover an earlier completion. Never
            // attribute an old result to a pending request or a failed attempt.
            if (!$action) return [];
            $task = $this->store->tasks($pair,cursor:$latest['id'],action:$action,completed:true)[0] ?? null;
            if (!$task || !$task['current']) return [];
        }
        $message = $this->store->previewMessage($pair,$task['id']);
        if (!$message) return [];
        $view = $this->mailbox->get($caller,(object)['message_id'=>$message]);
        if (!isset($view['content']->form[0]->plan->preview)) return [];
        $out = ['preview'=>['task_id'=>$task['id'],'message_id'=>$message,
            'created_at'=>$view['created_at'],'form'=>$view['content']->form]];
        if ($task['id'] !== $latest['id']) $out['preview_task'] = self::summary($task);
        return $out;
    }

    private function declare(array $pair, stdClass $input): array
    {
        $prior = $this->store->declarations($pair,key:$input->key)[0] ?? null;
        $withdraw = isset($input->withdraw);
        if (($prior['version'] ?? 0) >= $input->version || ($withdraw && !isset($prior['definition']))) {
            throw TaskState::stale();
        }
        if (!isset($prior['definition']) && count($this->store->declarations($pair)) >= 32) {
            throw new Fault('capacity',409,'Withdraw an action before adding another.');
        }
        $action = ['id'=>$prior['id'] ?? (string) Uuid::v7(),'key'=>$input->key,'version'=>$input->version,
            'revision'=>($prior['revision'] ?? 0) + 1];
        $this->store->saveDeclaration($pair,$action + ['definition'=>$withdraw ? null : $input]);
        return $action + ['withdrawn'=>$withdraw];
    }

    private function start(Context $caller, array $pair, stdClass $write): array
    {
        $input = $write->input;
        $action = $this->store->declarations($pair,$input->action_id)[0] ?? throw Fault::hidden();
        if ($action['revision'] !== $write->expected_revision || $action['version'] !== $input->version
            || !isset($action['definition'])) throw TaskState::stale();
        $definition = $action['definition'];
        $id = (string) Uuid::v7();
        $data = ['key'=>$action['key'],'title'=>$definition->title,'cancellable'=>$definition->cancellable,'state'=>'recorded'];
        if (isset($definition->form)) {
            $data['parameters'] = $input->answers ?? throw Fault::invalid();
            $data += $this->validate($caller,$pair,$definition->form,$data['parameters'],$id,'input');
        } elseif (isset($input->answers)) throw Fault::invalid();
        // Consume this selection even if a second click uses a fresh request ID.
        ++$action['revision'];
        $this->store->saveDeclaration($pair,$action);
        $this->store->saveTask($pair,[
            'id'=>$id,'revision'=>1,'action_id'=>$action['id'],'version'=>$action['version'],'data'=>$data,
            'expires_at'=>$write->expires_at,'message_id'=>$this->notify($caller,$pair,$write,$id,'recorded'),
        ]);
        return self::summary($this->store->tasks($pair,$id)[0]);
    }

    private function change(Context $caller, array $pair, stdClass $write, bool $agent, bool &$claimed): array
    {
        $input = $write->input;
        $task = $this->store->tasks($pair,$input->task_id)[0] ?? throw Fault::hidden();
        if (isset($input->message_id) && $input->message_id !== $task['message_id']) throw Fault::hidden();
        if ($task['revision'] !== $write->expected_revision) throw TaskState::stale();
        $state = TaskState::observe($task,$this->clock->now()->getTimestamp());
        $next = TaskState::advance($task,$state,$input,$agent);
        $claimed = $state === 'recorded' && $next === 'running';
        $data = &$task['data'];
        $data['state'] = $next;
        ++$task['revision'];
        if ($agent) {
            unset($data['detail']);
            foreach (['detail','form','result'] as $name) {
                if (isset($input->$name)) $data[$name] = $input->$name;
            }
            // Keep the result with the task. Alert the owner on the original thread.
            if ($next !== 'running') {
                $parent = TaskState::delivered($task) ? $task['message_id'] : ($data['delivered_parent'] ?? null);
                if ($parent) $this->notify($caller,$pair,$write,$task['id'],$next,$parent);
            }
        } else {
            if ($next === 'answered') {
                $data['answers'] = $input->answers;
                $data += $this->validate($caller,$pair,$data['form'],$input->answers,$task['id'],'answer');
            }
            if ($next !== 'cancelled') {
                if (TaskState::delivered($task)) $data['delivered_parent'] = $task['message_id'];
                $task['message_id'] = $this->notify($caller,$pair,$write,$task['id'],$next);
            }
        }
        $this->store->saveTask($pair,$task);
        return self::summary($task);
    }

    private function validate(Context $caller, array $pair, array $form, array $answers, string $task, string $prefix): array
    {
        $validated = [$prefix.'_text'=>Form::render($form,$answers)];
        $fields = array_column($answers,'values','id');
        $files = [];
        foreach ($form as $field) {
            if ($field->kind === 'file') array_push($files,...($fields[$field->id] ?? []));
        }
        if ($files) {
            $this->store->files($caller,$pair,$form,$answers,$task);
            $validated[$prefix.'_files'] = $files;
        }
        return $validated;
    }

    private static function summary(array $task): array
    {
        return array_intersect_key($task,array_flip(['id','action_id','version','revision','created_at','expires_at']))
            + array_intersect_key($task['data'],array_flip(['key','title','cancellable','state']));
    }

    // Only the hub's fixed notice and a server-issued ID go to the common delivery path.
    // No action label, parameter, result, command or arbitrary human text reaches a terminal here.
    private function notify(Context $caller, array $pair, stdClass $write, string $id, string $state, ?string $parent = null): string
    {
        $text = $parent ? "SoHub · Actions · $state · $id"
            : "SoHub task $id · $state. Check tasks.list by task_id. Never start without a fresh tasks.update claim.";
        $target = $parent ? ['in_reply_to'=>$parent] : ['target'=>(object)['kind'=>'contact_point','id'=>$pair['contact']]];
        $notice = (object) ['request_id'=>(string) Uuid::v7(),'expires_at'=>$write->expires_at,
            'input'=>(object)($target + ['content'=>(object)['type'=>'text','version'=>1,'text'=>$text]])];
        Contract::input(Operation::Send,$notice);
        $message = $this->mailbox->send($caller,$notice,taskNotice:true)->result['id'];
        $this->store->notice($message,$id,$state);
        return $message;
    }
}
