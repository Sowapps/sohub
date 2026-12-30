<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Application\SowappsGuides;
use Sowapps\SoHub\Http\Mcp\Tools;
use Sowapps\SoHub\Infrastructure\{Database, PersonalGuides};
use Sowapps\SoHub\Protocol\{Fault, Operation};
use Symfony\Component\HttpFoundation\Request;

$guides = function (string $caller, string $device, ?array $change=null, int $status=200) use ($f,$web,$origin): array {
    $headers = ['CONTENT_TYPE'=>'application/json','HTTP_ORIGIN'=>$origin,
        'HTTP_X_SOHUB_VIEW'=>$f->id($caller),'HTTP_AUTHORIZATION'=>'Bearer test-web-'.$caller];
    $url = $origin.'/app/guides?device_id='.$f->id($device);
    $response = $web->handle(Request::create($url,$change ? 'POST' : 'GET',server:$headers,
        content:$change ? json_encode($change,JSON_THROW_ON_ERROR) : null));
    $f->check($response->getStatusCode()===$status,"Guides expected $status received ".$response->getStatusCode());
    $f->check($response->headers->hasCacheControlDirective('no-store'), 'Private setting');
    if ($status !== 200) return [];
    $result = json_decode($response->getContent(),true,16,JSON_THROW_ON_ERROR);
    $f->check($result['device_id'] === $f->id($device), 'Same destination');
    return array_column($result['items'], null, 'module');
};
$change = fn(string $decision, int $revision=0) =>
    ['module'=>'plans','version'=>2,'decision'=>$decision,'expected_revision'=>$revision];
$listed = fn(string $actor)=>array_column($f->api($actor, Operation::Devices->value, 200)['result']['items'],null,'id');
$guides('phone','private',null,404);
$guides('phone','remote',null,404);
$guides('phone','shared',$change('recommend'),404);
$guides('limited','mobile',null,403);
$guides('phone','mobile',$change('adopt') + ['command'=>'GO'],400);
$guides('phone','mobile',['version'=>1]+$change('adopt'),409);
$home = $f->id('home');
$laptop = $f->id('laptop');
$f->sql("INSERT INTO device (id, organization_id, owner_id, name) VALUES (?,?,?,'Laptop')",
    [$laptop,$home,$f->id('person')]);
$guides('phone','laptop',null,404);
foreach (['phone','limited'] as $name) {
    $f->sql('INSERT INTO allowed_device VALUES (?,?,?)',[$home,$f->id($name),$laptop]);
}
$f->sql("INSERT INTO contact_point (id,organization_id,actor_id,device_id,instance_id,name,capabilities)
    VALUES (?,?,?,?,?,'Laptop','[]')",[$f->id('laptop.point'),$home,$f->id('person'),$laptop,$f->id('laptop.run')]);
$f->sql("UPDATE access_context SET source_id=?,channel='web' WHERE id=?",[$f->id('laptop.point'),$f->id('limited')]);
$guides('phone','laptop',$change('adopt'),403);
$guides('phone','laptop',$change('recommend'));
$f->check(!isset($listed('phone')[$laptop]['guides']),'A recommendation discloses no selection');
$guides('limited','laptop',$change('adopt'),409);
$accepted = $guides('limited','laptop',$change('adopt',1));
$f->check($accepted['plans']['active_version']===2 && $accepted['night']['revision']===0,'Independent adoption');
$devices = $listed('phone');
$mcp = static function () use ($f): array {
    $result = (new Tools($f->registry))->call($f->id('phone'), [Operation::Devices],
        (object)['name'=>Operation::Devices->tool()]);
    return array_column($result['structuredContent']['result']['items'],null,'id');
};
$f->check($devices[$laptop]['guides'] === SowappsGuides::selected(['plans'=>2])
    && !isset($devices[$f->id('mobile')]['guides']) && !isset($listed('other')[$laptop]), 'Scoped exact guide text');
$f->check($mcp()[$laptop]['guides'] === $devices[$laptop]['guides'], 'MCP and API readers agree');
$guides('phone','laptop',$change('withdraw',2),403);
$guides('limited','laptop',$change('withdraw',1),409);
$adapter = new PersonalGuides(new Database($db));
foreach ([0,1] as $previous) {
    try {
        $adapter->save($laptop,'plans',$previous,'withdraw',2,null);
        throw new RuntimeException('Stale write accepted');
    } catch (Fault $error) {
        $f->check($error->status===409, 'Atomic revision conflict');
    }
}
$guides('limited','laptop',$change('withdraw',2));
$f->check(!isset($listed('phone')[$laptop]['guides']) && !isset($mcp()[$laptop]['guides']),
    'Withdrawal removes the guide on the next HTTP and MCP reads');
$guides('phone','laptop',$change('recommend',3),409);
$guides('limited','laptop',$change('adopt',3));
$f->sql('UPDATE device SET revoked_at=now() WHERE id=?',[$laptop]);
$guides('phone','laptop',null,404);
$f->check(!isset($listed('phone')[$laptop]) && !$f->sql('SELECT 1 FROM device_guide WHERE device_id=?',[$laptop])->fetchColumn(),
    'Revocation removes both choice and access');
