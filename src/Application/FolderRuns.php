<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

use Psr\Clock\ClockInterface;
use Sowapps\SoHub\Protocol\{Fault, Form, Operation};
use stdClass;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Uid\Uuid;

final readonly class FolderRuns
{
    public function __construct(private LaunchStore $store, private ClockInterface $clock = new Clock()) {}

    public function call(Context $viewer, Operation $op, stdClass $query): Outcome
    {
        if (!$op->writes()) return new Outcome($this->read($viewer,(array)$query));

        $intent = hash('sha256',$op->value.Form::canon($query));
        $prior = $this->store->receipt($viewer,$query->request_id,$intent);
        if ($prior !== null) return new Outcome($prior,$query->request_id);
        $ttl = strtotime($query->expires_at) - $this->clock->now()->getTimestamp();
        if ($ttl <= 0) throw new Fault('expired',410,'This request has expired.');
        if ($ttl > 300) throw Fault::invalid();

        $input = $query->input;
        $profiles = $this->store->offers($viewer);
        if ($op === Operation::Launch) {
            $profile = $profiles[$input->offer_id] ?? throw Fault::hidden();
            if ($profile['revision'] !== $input->revision) throw self::changed();
            $agent=$input->kind==='agent';
            if ($agent !== ($profile['contract']==='agent.start.v1') || ($agent && isset($input->hidden_names))) {
                throw Fault::invalid();
            }
            if ($agent && $profile['consumed']) throw self::changed();
            $hidden = $input->hidden_names ?? false;
            if ($hidden && empty($profile['hidden_names'])) throw Fault::hidden();
            $targets = self::select($profile);
            if (!$targets) {
                // Classify only an authorized, current offer. Never infer a host from a hidden target.
                if ($profile['current'] && $profile['hosts'] && !array_filter($profile['hosts'],
                    static fn ($host) => $host['online'])) throw Fault::offline();
                throw Fault::unavailable();
            }
            $items = array_map(fn($host) => $this->store->record($viewer,$profile,$host,$input->kind,
                hidden:$hidden,startUntil:$agent?$query->expires_at:null),$targets);
        } else {
            $run = $this->store->find($viewer,$input->run_id);
            $profile = $profiles[$run['profile_id']] ?? throw Fault::denied();
            if ($run['revision'] !== $input->expected_revision) throw self::changed();
            $items = [$this->control($viewer,$profile,$run,$input->action)];
        }
        $result = ['items'=>array_map(self::present(...),$items)];
        $this->store->remember($viewer,$query->request_id,$profile['id'],$intent,$result);
        return new Outcome($result,$query->request_id,true);
    }

    private function control(Context $viewer, array $profile, array $run, string $action): array
    {
        if ($run['kind']==='agent') throw self::changed();
        if ($action === 'stop' && in_array($run['state'],['recorded','running','waiting'],true)) {
            return $this->store->update($run,'stop_requested',$run['percent']);
        }
        if ($action === 'retry' && $run['retryable'] && $profile['revision'] === $run['offer_revision']) {
            foreach (self::select($profile) as $host) {
                if ($host['host_id'] === $run['host_id'] && $host['online']) {
                    return $this->store->record($viewer,$profile,$host,$run['kind'],$run['id'],$run['hidden_names']);
                }
            }
            throw Fault::unavailable();
        }
        if (in_array($action,['yes','no'],true) && $run['state'] === 'waiting' && $run['answer'] === null) {
            return $this->store->update($run,'running',60,$action);
        }
        throw self::changed();
    }

    private static function changed(): Fault
    {
        return new Fault('conflict',409,'Review the current offer or run before continuing.');
    }

    public static function select(array $profile): array
    {
        if (($profile['contract'] ?? null)==='agent.start.v1'
            && ($profile['consumed'] || !in_array($profile['scope'],['target','group'],true))) return [];
        $targets = $profile['hosts'];
        if (!$profile['current'] || !$targets || count($targets)>32) return [];
        if ($profile['scope'] === 'target' && count($targets)!==1) return [];
        if ($profile['scope'] === 'all') return $targets;
        foreach ($targets as $target) {
            if ($target['online']) return [$target];
        }
        return [];
    }

    private static function present(array $row): array
    {
        $data = array_intersect_key($row,array_flip(['id','folder','server','author','state','kind',
            'created_at','revision','percent','retryable','answer']));
        if ($row['state']==='waiting') $data['question']='include_count';
        if ($row['kind']==='agent') $data['agent']=$row['agent'];
        if (!empty($row['hidden_names'])) $data['hidden_names']=true;
        if ($data['answer']===null) unset($data['answer']);
        return $data;
    }

    private function read(Context $viewer, array $filter): array
    {
        $result = ['offers'=>[],'items'=>[]];
        if (isset($filter['run_id'])) {
            if (array_diff(array_keys($filter),['cursor','run_id','name'])) throw Fault::invalid();
            $page = $filter['cursor'] ?? '1';
            if (!preg_match('/^[1-9][0-9]{0,3}$/D',$page)) throw Fault::invalid();
            $run = $this->store->find($viewer,$filter['run_id']);
            if ($run['kind']==='agent' && isset($filter['name'])) throw Fault::invalid();
            // A write receipt or a cached history row can never be used as a live invitation.
            $item=self::present($run);
            if ($run['kind']==='agent' && $run['state']==='completed' && $run['context_id']===$viewer->id
                && $viewer->canChooseTiming() && in_array(Operation::History,$viewer->operations,true)
                && in_array(Operation::Launch,$viewer->operations,true)) {
                $offer=$this->store->offers($viewer)[$run['profile_id']] ?? null;
                if ($offer && $offer['current'] && $offer['revision']===$run['offer_revision']) {
                    $contact=$this->store->readyContact($viewer,$run);
                    if ($contact!==null) $item['ready_contact']=$contact;
                }
            }
            $result['items'][] = $item;
            $lines=$run['output'];
            if (isset($filter['name'])) {
                // Match literal names across all pages. The optional count is metadata.
                if ($run['answer']==='yes' && ($lines[0] ?? null)==='Files: '.(count($lines)-1)) array_shift($lines);
                $pattern='/'.preg_quote($filter['name'],'/').'/iu';
                $lines=array_values(array_filter($lines,static fn(string $line)=>preg_match($pattern,$line)===1));
            }
            $result['lines'] = array_slice($lines,((int)$page-1)*20,20);
            if (count($lines) > (int)$page*20) $result['next']=(string)((int)$page+1);
            return $result;
        }
        if (isset($filter['name'])) throw Fault::invalid();
        if (isset($filter['cursor']) && !Uuid::isValid($filter['cursor'])) throw Fault::invalid();
        if (isset($filter['date'])) {
            $date = explode('-',$filter['date']);
            if (!preg_match('/^\d{4}-\d\d-\d\d$/D',$filter['date'])
                || !checkdate((int)$date[1],(int)$date[2],(int)$date[0])) throw Fault::invalid();
        }
        foreach ($this->store->offers($viewer) as $profile) {
            $targets = self::select($profile);
            // A group preview follows the same order as acceptance. Only a receipt pins the host.
            $server = in_array($profile['scope'],['group','network'],true)
                ? ($targets[0]['label'] ?? $profile['group'])
                : ($profile['hosts'][0]['label'] ?? $profile['group']);
            $result['offers'][] = array_intersect_key($profile,array_flip(['id','revision','folder','group','scope']))
                + ['available'=>(bool)$targets,'server'=>$server]
                + ($profile['contract']==='agent.start.v1' ? ['contract'=>$profile['contract'],'agent'=>$profile['agent']] : [])
                + (!empty($profile['hidden_names']) && $profile['current'] ? ['hidden_names'=>true] : []);
        }
        $rows = $this->store->history($viewer,$filter);
        if (count($rows)>20) $result['next']=$rows[19]['id'];
        $result['items']=array_map(self::present(...),array_slice($rows,0,20));
        return $result;
    }
}
