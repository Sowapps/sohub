<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

use Sowapps\SoHub\Protocol\{Fault, Operation};

/** A host advances one durable step. A read cannot be repeated after an uncertain completion. */
final readonly class InspectionWorker
{
    public function __construct(private LaunchStore $store, private Access $access,
        private Transaction $transactions, private string $profile, private string $host,
        private string $definition, private FolderReader $reader) {}

    public function step(string $contextId, string $id): string
    {
        $step = $this->transactions->transaction(function () use ($contextId,$id) {
            $actor = $this->access->current($contextId);
            if (!in_array(Operation::Launch,$actor->operations,true)) throw Fault::denied();
            $offer = $this->store->offers($actor)[$this->profile] ?? throw Fault::denied();
            $run = $this->store->find($actor,$id);
            if ($run['profile_id']!==$this->profile || $run['context_id']!==$contextId ||
                $run['host_id']!==$this->host || $run['definition']!==$this->definition) throw Fault::denied();
            if ($run['state']==='stop_requested') {
                return $this->store->update($run,'stopped',$run['percent'])['state'];
            }
            if (!in_array($run['state'],['recorded','running'],true)) return $run['state'];
            if ($run['claimed_at']!==null) return 'running';
            $host = array_column($offer['hosts'],null,'host_id')[$this->host] ?? null;
            if (!$offer['current'] || !$host || $offer['revision']!==$run['offer_revision']) throw Fault::denied();
            if (!$host['online']) throw Fault::unavailable();
            if ($run['state']==='recorded') return $this->store->update($run,'running',10)['state'];
            if ($run['answer']===null) return $this->store->update($run,'waiting',40)['state'];
            return $this->store->claim($run);
        });
        if (is_string($step)) return $step;
        // Outside the retrying transaction. The exclusive claim was committed before invoking the adapter.
        try {
            $lines=$this->reader->inspect($step['kind'],$step['answer']==='yes');
            $state='completed';
        } catch (\RuntimeException) {
            $lines=[];
            $state='failed';
        }
        return $this->transactions->transaction(function () use ($step,$state,$lines,$contextId,$id) {
            $actor=$this->access->current($contextId);
            $current=$this->store->find($actor,$id);
            if ($current['state']==='stop_requested') return $this->store->update($current,'stopped',$current['percent'])['state'];
            return $this->store->update($step,$state,100,lines:$lines)['state'];
        });
    }
}
