<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Application\{FolderReader, InspectionInterrupted};
use Sowapps\SoHub\Infrastructure\OutboundInspection;
use Sowapps\SoHub\Protocol\Operation;

require __DIR__.'/inspection-channel.php';
$binding=[$exact['offer_id'],$north,$definitions[$north]];
foreach (['read','withdraw','lost','after','different'] as $variant) {
    $id=$call(Operation::Launch,$exact,202)['items'][0]['id'];
    $local=$factory($north,$exact['offer_id'],$disk);
    $local->step($phone,$id);
    $local->step($phone,$id);
    $action($read($id),'yes');
    $endpoint=$variant==='different' ? [$exact['offer_id'],$south,$definitions[$south]] : $binding;
    [$reader,$close,$stream]=inspectionChannel($path,$endpoint,$variant==='after');
    try {
        if ($variant==='different') {
            try {
                $factory($north,$exact['offer_id'],$reader);
                throw new LogicException('A South reader was assigned to North');
            } catch (InvalidArgumentException) {}
            $reader=new OutboundInspection($stream,$binding);
        }
        if ($variant==='lost') fclose($stream);
        if ($variant==='withdraw') {
            $withdraw=fn()=>$f->sql('DELETE FROM launch_access WHERE context_id=? AND profile_id=?',[$phone,$exact['offer_id']]);
            $reader=new class($reader,$withdraw) implements FolderReader {
                public function __construct(private FolderReader $remote,private Closure $withdraw) {}
                public function inspect(string $kind,bool $count): array {
                    $lines=$this->remote->inspect($kind,$count);
                    ($this->withdraw)();
                    return $lines;
                }
            };
        }
        $outbound=$factory($north,$exact['offer_id'],$reader);
        $result=$outbound->step($phone,$id);
        if ($variant==='read') {
            $f->check($result==='completed' && $call(Operation::Launches,['run_id'=>$id])['lines']===$first['lines'],
                'Database-free outbound host matches the local reader');
            try {
                $reader->inspect('images',false);
                throw new LogicException('Second read on a used service channel');
            } catch (InspectionInterrupted) {}
        } elseif ($variant==='withdraw') {
            $f->check($result==='stopped','Withdraw after a remote read suppresses publication');
            $call(Operation::Launches,['run_id'=>$id],404);
            $f->sql('INSERT INTO launch_access VALUES (?,?)',[$phone,$exact['offer_id']]);
        } else {
            $f->check($result==='running' && $local->step($phone,$id)==='running','Uncertain dispatch is never reassigned');
            $f->sql("UPDATE launch_run SET claimed_at=now()-interval '61 seconds' WHERE id=?",[$id]);
            $f->check($read($id)['state']==='unknown','Interrupted delivery becomes uncertain');
            $action($read($id),'retry',409);
        }
        if ($variant!=='read') $f->check(!$call(Operation::Launches,['run_id'=>$id])['lines'],'No output across failed boundaries');
    } finally {
        $close(in_array($variant,['read','withdraw'],true));
    }
}
