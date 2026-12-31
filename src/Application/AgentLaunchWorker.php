<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

use Sowapps\SoHub\Protocol\{Fault, Operation};

/** One irrevocable claim per approved revision. No launcher call inside a retryable transaction. */
final readonly class AgentLaunchWorker
{
    public function __construct(private LaunchStore $store, private Access $access,
        private Transaction $transactions, private string $profile, private string $host,
        private string $definition, private AgentLauncher $launcher)
    {
        if (!$launcher->matches($profile,$host,$definition)) throw new \InvalidArgumentException('Launcher assignment mismatch');
    }

    private function assigned(string $context, string $id): array
    {
        $run=$this->store->assigned($id,$context,$this->profile,$this->host,$this->definition);
        if ($run['kind']!=='agent') throw Fault::denied();
        return $run;
    }

    private function authorized(array $run): bool
    {
        try {
            $actor=$this->access->current($run['context_id']);
        } catch (Fault $error) {
            if ($error->status!==403) throw $error;
            return false;
        }
        if (!in_array(Operation::Launch,$actor->operations,true)) return false;
        $offer=$this->store->offers($actor)[$this->profile] ?? null;
        if (!$offer || $offer['contract']!=='agent.start.v1' || !$offer['current']
            || !in_array($offer['scope'],['target','group'],true) || $offer['revision']!==$run['offer_revision']
            || $offer['version']!==$run['agent_revision'] || $offer['agent']!==$run['agent']) return false;
        // The group order matters only at acceptance. Recovery stays with the receipt's host.
        $host=array_column($offer['hosts'],null,'host_id')[$this->host] ?? null;
        return $host && $host['online'] && $host['definition']===$this->definition;
    }

    public function step(string $context, string $id): string
    {
        $claim=$this->transactions->transaction(function () use ($context,$id) {
            $run=$this->assigned($context,$id);
            if ($run['state']!=='recorded' || $run['claimed_at']!==null) return $run['state'];
            if (!$run['within_deadline'] || !$this->authorized($run)) return $this->store->update($run,'stopped',0)['state'];
            return $this->store->claim($run);
        });
        if (is_string($claim)) return $claim;

        // A crash from here on leaves a committed claim that ages into unknown.
        $blocked=$this->transactions->transaction(function () use ($context,$id,$claim) {
            $run=$this->assigned($context,$id);
            if ($run['state']!=='running' || $run['revision']!==$claim['revision'] || !$run['claimed_at']) return $run['state'];
            if (!$run['within_deadline'] || !$this->authorized($run)) return $this->store->update($run,'stopped',0)['state'];
            return null;
        });
        if ($blocked!==null) return $blocked;
        $result=$this->launcher->start();
        return $this->transactions->transaction(function () use ($context,$id,$result) {
            $run=$this->assigned($context,$id);
            if ($run['state']!=='running') return $run['state'];
            $state=$result===null || !$this->authorized($run) ? 'unknown' : ($result?'completed':'failed');
            if ($state==='completed' && $result instanceof LaunchedSession) {
                $this->store->bindSession($run,$result);
            }
            return $this->store->update($run,$state,$state==='completed'?100:$run['percent'])['state'];
        });
    }
}
