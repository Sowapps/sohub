<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Protocol\Operation;
use Symfony\Component\HttpFoundation\Request;

$point = $active['contact_point_id'];
$read = function (?string $contact, ?array $change=null, int $status=200, string $actor='phone')
    use ($f,$web,$origin): array {
    $headers = ['CONTENT_TYPE'=>'application/json','HTTP_ORIGIN'=>$origin,
        'HTTP_X_SOHUB_VIEW'=>$f->id($actor),'HTTP_AUTHORIZATION'=>'Bearer test-web-'.$actor];
    $url = $origin.'/app/reception'.($contact ? '?contact_point_id='.$contact : '');
    $response = $web->handle(Request::create($url,$change ? 'POST' : 'GET',server:$headers,
        content:$change ? json_encode($change,JSON_THROW_ON_ERROR) : null));
    $f->check($response->getStatusCode()===$status,"Reception expected $status received ".$response->getStatusCode());
    return $status === 200 ? json_decode($response->getContent(),true,16,JSON_THROW_ON_ERROR) : [];
};
$set = fn(string $scope, array $values, int $revision=0) =>
    ['scope'=>$scope,'expected_revision'=>$revision,'settings'=>(object)$values];
$poll = fn(string $id) => $call(Operation::Poll,['reception'=>$id],bearer:$key)['reception'] ?? null;
$f->check(!isset($call(Operation::Poll,[],bearer:$key)['reception']), 'Old readers keep their contract');
$f->check(!$poll($f->id('outsider.point')), 'No policy for another binding');
$read(null,null,403,'other');
$read($f->id('outsider.point'),null,404);
$read($point,$set('contact',['text_limit'=>true]),400);
$read($point,$set('contact',['image'=>'git']),400);
$read($point,$set('contact',['path'=>'/tmp']),400);
$f->check($read(null)['defaults']['text_limit']===4096,'Initial threshold');
$read(null,$set('server',['text_limit'=>128,'image'=>'file']));
$read($point,$set('device',['text_limit'=>2048,'text_large'=>'file']));
$read($point,$set('contact',['text_limit'=>64]));
$read($point,$set('contact',['text_limit'=>75]),409);
$effective = $poll($point);
$f->check($effective['instance']===$f->id('live.run') && $effective['contact_point_id']===$point
    && $effective['settings']['text_limit']===64 && $effective['settings']['text_large']==='file'
    && $effective['settings']['image']==='file' && !isset($effective['settings']['code_limit']), 'Overlay per field');
$read($point,$set('contact',[],1));
$f->check($poll($point)['settings']['text_limit']===2048,'Clear restores device choice');
$read($point,$set('contact',[],1),409);
$read($point,$set('device',[],1));
$f->check($poll($point)['settings']['text_limit']===128,'Device clear restores server choice');
$f->sql('UPDATE host_binding SET revoked_at=now() WHERE context_id=?',[$host['id']]);
$f->check(!$poll($point),'Revoked binding cannot read a policy');
