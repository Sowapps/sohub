<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Protocol\Operation;

$keep = ['sessions'=>'retained'];
$see = fn () => $call(Operation::History, $filter+$keep)['activity'] ?? [];
$contact = $active['contact_point_id'];
$report = function (string $state, int $age, int $expected=200, array $extras=[], ?string $bearer=null)
    use ($f,$contact,$api,$key): void {
    $payload = ['request_id'=>(string) Symfony\Component\Uid\Uuid::v7(),
        'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',time()+5),
        'input'=>$extras+['contact_point_id'=>$contact,'instance'=>$f->id('live.run'),
            'client'=>'Codex','server'=>'Atlas','project'=>'Sample','state'=>$state,
            'observed_at'=>gmdate('Y-m-d\TH:i:s\Z',time()-$age)]];
    $request = Symfony\Component\HttpFoundation\Request::create(Operation::Activity->path(),'POST',
        server:['HTTP_AUTHORIZATION'=>'Bearer '.($bearer??$key),'CONTENT_TYPE'=>'application/json'],
        content:json_encode($payload));
    $result = $api->handle($request);
    $f->check($result->getStatusCode()===$expected,'Report '.$state.' status '.$result->getStatusCode().' expected '.$expected);
    if ($expected===200) $f->check($api->handle($request)->getStatusCode()===200,'Repeat report');
};
$report('idle',7);
$f->check($see()['state']==='idle','Live status visible');
$report('working',6,404,['instance'=>$f->id('other-instance')]);
$report('working',6,404,bearer:$otherHost['credential']);
$report('permission',5);
$incident=fn ()=>$f->sql('SELECT intervention FROM session_activity WHERE contact_id=?',[$contact])->fetchColumn();
$old=$incident();
$report('permission',4);
$f->check($old && $incident()===$old,'One continuing alert');
$report('idle',7,409);
$report('idle',0,400,['project'=>'/home/private']);
$report('unknown',0,400,['draft'=>'secret']);
$report('working',2);
$f->check(!$incident() && $see()['state']==='working','Clear approval');
$items=$call(Operation::Contacts, $keep+['query'=>'Atlas'])['items'];
$f->check(count($items)===1 && $items[0]['activity']['project']==='Sample','Folder visible to owner');
$f->check(!isset($call(Operation::History,$filter)['activity']),'No unrequested details');
$f->sql("UPDATE session_activity SET observed_at=now()-interval '16 seconds'");
$f->check($see()['state']==='unknown','Stale observation');
