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
        private string $definition, private FolderReader $reader)
    {
        if ($reader instanceof BoundFolderReader && !$reader->matches($profile,$host,$definition)) {
            throw new \InvalidArgumentException('Reader assignment mismatch');
        }
    }

    private function assigned(string $contextId, string $id): array
    {
        return $this->store->assigned($id,$contextId,$this->profile,$this->host,$this->definition);
    }

    private function authorized(array $run): bool
    {
        try {
            $actor = $this->access->current($run['context_id']);
        } catch (Fault $error) {
            if ($error->status !== 403) throw $error;
            return false;
        }
        if (!in_array(Operation::Launch,$actor->operations,true)) return false;
        $offer = $this->store->offers($actor)[$this->profile] ?? null;
        if (!$offer || !$offer['current'] || $offer['revision']!==$run['offer_revision']) return false;
        if (!empty($run['hidden_names']) && empty($offer['hidden_names'])) return false;
        $host = array_column($offer['hosts'],null,'host_id')[$this->host] ?? null;
        return $host && $host['online'] && $host['definition']===$this->definition;
    }

    public function step(string $contextId, string $id): string
    {
        $step = $this->transactions->transaction(function () use ($contextId,$id) {
            $run = $this->assigned($contextId,$id);
            if ($run['kind']==='agent') throw Fault::denied();
            if ($run['claimed_at']!==null || !in_array($run['state'],['stop_requested','recorded','running'],true)) {
                return $run['state'];
            }
            if ($run['state']==='stop_requested' || !$this->authorized($run)) {
                return $this->store->update($run,'stopped',$run['percent'])['state'];
            }
            if ($run['state']==='recorded') return $this->store->update($run,'running',10)['state'];
            if ($run['answer']===null) return $this->store->update($run,'waiting',40)['state'];
            return $this->store->claim($run);
        });
        if (is_string($step)) return $step;
        // Outside the retrying transaction. The exclusive claim was committed before invoking the adapter.
        try {
            if (!empty($step['hidden_names'])) {
                if (!$this->reader instanceof HiddenFolderReader) throw new \RuntimeException('Hidden names unavailable');
                $lines=$this->reader->inspectHidden($step['kind'],$step['answer']==='yes');
            } else {
                $lines=$this->reader->inspect($step['kind'],$step['answer']==='yes');
            }
            $state='completed';
        } catch (InspectionInterrupted) {
            // The read may have happened. Leave the exclusive claim to expire
            // into uncertainty. Never advertise a confirmed retryable failure.
            return $this->transactions->transaction(fn()=>$this->assigned($contextId,$id)['state']);
        } catch (\RuntimeException) {
            $lines=[];
            $state='failed';
        }
        return $this->transactions->transaction(function () use ($step,$state,$lines,$contextId,$id) {
            $current=$this->assigned($contextId,$id);
            if ($current['state']==='unknown') return 'unknown';
            if ($current['state']==='stop_requested' || !$this->authorized($current)) {
                return $this->store->update($current,'stopped',$current['percent'])['state'];
            }
            return $this->store->update($step,$state,100,lines:$lines)['state'];
        });
    }
}
