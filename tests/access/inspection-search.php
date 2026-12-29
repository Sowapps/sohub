<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Protocol\Operation;

// Search the whole run before applying its page cursor. The count is never a filename.
$findName=static fn(string $id,string $name)=>$call(Operation::Launches,['run_id'=>$id,'name'=>$name]);
$f->check($findName($run,'FILE-9.MD')['lines']===['file-9.md'] && !$findName($run,'Files:')['lines']
    && !$findName($run,'file-.*')['lines'],'Case-insensitive literal matching beyond the first page');
$matches=$findName($run,'.md');
$f->check(count($matches['lines'])===20 && count($call(Operation::Launches,
    ['run_id'=>$run,'name'=>'.md','cursor'=>$matches['next']])['lines'])===6,'Page only matching names');
$call(Operation::Launches,['name'=>'file'],400);
$withHidden=$exact+['hidden_names'=>true];
$call(Operation::Launch,$withHidden,404);
$permit=static fn(bool $allow)=>$f->sql('UPDATE launch_access SET hidden_names=? WHERE context_id=? AND profile_id=?',
    [$allow?'true':'false',$phone,$exact['offer_id']]);
$permit(true);
$f->check(array_column($call(Operation::Launches,[])['offers'],null,'id')[$exact['offer_id']]['hidden_names']===true,
    'Grant belongs to the requesting context and profile');
foreach ([false,true] as $allowedHost) {
    $startHidden=$f->id($allowedHost?'allowed.hidden':'denied.hidden');
    $privateRun=$call(Operation::Launch,$withHidden,202,request:$startHidden)['items'][0];
    $privateId=$privateRun['id'];
    $f->check($privateRun['hidden_names']===true,'The immutable receipt preserves the hidden request');
    $worker=$factory($north,$exact['offer_id'],$disk);
    $worker->step($phone,$privateId);
    $worker->step($phone,$privateId);
    $action($read($privateId),'no');
    [$targetReader,$finish]=inspectionChannel($path,[$exact['offer_id'],$north,$definitions[$north]],allowHidden:$allowedHost);
    try {
        $worker=$factory($north,$exact['offer_id'],$targetReader);
        $f->check($worker->step($phone,$privateId)===($allowedHost?'completed':'failed'),'Host independently authorizes hidden names');
    } finally { $finish(); }
    $f->check($findName($privateId,'.hidden')['lines']===($allowedHost?['.hidden.md']:[]),'No name on host refusal');
}
$details=(object)['name'=>Operation::Launches->tool(),'arguments'=>(object)['run_id'=>$privateId]];
$f->check($tools->call($pc,$allowed,$details)['isError'],'Separate viewer cannot read the hidden listing');
$retiring=$call(Operation::Launch,$withHidden,202)['items'][0]['id'];
$permit(false);
$f->check($factory($north,$exact['offer_id'],$disk)->step($phone,$retiring)==='stopped','Withdraw before a read');
$call(Operation::Launches,['run_id'=>$privateId],404);
$call(Operation::Launch,$withHidden,404,request:$startHidden);
$f->check(!in_array($privateId,array_column($call(Operation::Launches,[])['items'],'id'),true)
    && $findName($run,'file-9.md')['lines']===['file-9.md'],'Withdrawal removes only the restricted result');
