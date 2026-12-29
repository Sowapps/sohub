<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Protocol\Operation;

// Keep both hosts connected with independent fixture identities. Only the pinned host may read.
$exercise = static function (string $context, string $scope, string $host) use (
    $f,$phone,$call,$tools,$allowed,$factory,$refusal,$north,$south,$definitions,$path
) {
    $profile=$f->id('inspect.'.$scope);
    $server=$host===$north?'North':'South';
    $other=$host===$north?$south:$north;
    $invoke=static function (Operation $op, array $input, int $status=200) use ($f,$context,$profile,$phone,$call,$tools,$allowed) {
        $request=$op->writes()?$f->id($context.'.'.$profile.'.'.$op->value):null;
        if ($context===$phone) return $call($op,$input,$status,request:$request);
        $args=$op->writes()?['request_id'=>$request,'expires_at'=>$f->ids['write_time'],'input'=>(object)$input]:$input;
        $reply=$tools->call($context,$allowed,(object)['name'=>$op->tool(),'arguments'=>(object)$args]);
        $f->check(!$reply['isError'],'Authorized MCP inspection');
        return $reply['structuredContent']['result'];
    };
    $offer=array_column($invoke(Operation::Launches,[])['offers'],null,'id')[$profile];
    $f->check($offer['available'] && $offer['server']===$server,'Preview follows the first available host');
    $input=['offer_id'=>$profile,'revision'=>$offer['revision'],'kind'=>'images'];
    $accepted=$invoke(Operation::Launch,$input,202)['items'];
    $f->check(array_column($accepted,'server')===[$server],'One accepted host');
    $id=$accepted[0]['id'];
    if ($host===$south) {
        // North recovers before the requester receives its first usable receipt.
        $f->sql("UPDATE launch_target SET online_until=now()+interval '1 hour' WHERE profile_id=? AND host_id=?",[$profile,$north]);
        $latest=array_column($invoke(Operation::Launches,[])['offers'],null,'id')[$profile];
        $f->check($latest['server']==='North','The next request would select a different host');
    }
    $f->check($invoke(Operation::Launch,$input)['items']==$accepted,'Lost receipt never selects again');
    $jobs=$f->sql('SELECT id FROM launch_run WHERE context_id=? AND profile_id=? AND kind=?',[$context,$profile,'images']);
    $f->check($jobs->fetchAll(PDO::FETCH_COLUMN)===[$id],'Exactly one job after reconnect');
    $southRoot=sys_get_temp_dir().'/inspection-'.bin2hex(random_bytes(12));
    mkdir($southRoot,0700);
    touch($southRoot.'/South.png');
    try {
        $workers=$close=[];
        foreach ([$north=>$path,$south=>$southRoot] as $member=>$root) {
            if ($scope==='target' && $member!==$host) continue;
            [$adapter,$close[$member]]=inspectionChannel($root,[$profile,$member,$definitions[$member]]);
            $workers[$member]=$factory($member,$profile,$adapter);
        }
        if ($scope==='group') $refusal(fn()=>$workers[$other]->step($context,$id));
        $worker=$workers[$host];
        $worker->step($context,$id);
        $worker->step($context,$id);
        $question=$invoke(Operation::Launches,['run_id'=>$id])['items'][0];
        $f->check($question['question']==='include_count','The original caller sees the question');
        $answer=['run_id'=>$id,'expected_revision'=>$question['revision'],'action'=>'yes'];
        $invoke(Operation::ControlRun,$answer,202);
        $f->check($worker->step($context,$id)==='completed','The selected host read its own root');
        $invoke(Operation::ControlRun,$answer);
        $f->check($worker->step($context,$id)==='completed','Replaying the answer cannot reopen a finished inspection');
        $result=$invoke(Operation::Launches,['run_id'=>$id]);
        $f->check($result['lines']===['Files: 1',$host===$north?'skip.png':'South.png'],'Only the selected host returned output');
    } finally {
        foreach ($close as $member=>$finish) $finish($member===$host);
        unlink($southRoot.'/South.png');
        rmdir($southRoot);
    }
};
$exercise($phone,'target',$north);
$exercise($pc,'target',$north);
$exercise($phone,'group',$north);
$f->sql('UPDATE launch_target SET online_until=now() WHERE profile_id=? AND host_id=?',[$f->id('inspect.group'),$north]);
$exercise($pc,'group',$south);
