<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Infrastructure\{BearerIdentity, Database, WorkstationGrant};
use Sowapps\SoHub\Http\Workstation;
use Sowapps\SoHub\Protocol\Fault;
use Symfony\Component\HttpFoundation\Request;

(function () use ($f,$db,$call,$api,$mcp,$text) {
    $store = new Database($db);
    $viewer = $f->registry->view($f->id('phone'));
    $lease = new WorkstationGrant($store,$viewer->source);
    foreach (['lease','host','session'] as $name) {
        $keys[$name] = 'sh_'.bin2hex(random_bytes(32));
        $prints[$name] = hash('sha256',$keys[$name]);
    }
    $lease->provision($f->registry,$viewer->id,'Workstation',$prints);
    try {
        $lease->provision($f->registry,$viewer->id,'Workstation',$prints);
        throw new RuntimeException('Duplicate enrollment accepted');
    } catch (Fault) {}
    $route = new Workstation($lease);
    $request = static fn ($key) => Request::create('https://example.test/api/v1/workstation/lease','POST',[],[],[],
        ['HTTP_AUTHORIZATION'=>'Bearer '.$key]);
    $refresh = static fn ($key) => $route->handle($r=$request($key),BearerIdentity::workstation($r));
    foreach (['host','session'] as $name) {
        $f->check($refresh($keys[$name])->getStatusCode()===403,'Only a dedicated grant can renew');
    }
    $load = static function () use ($keys,$refresh,$f) {
        $result=$refresh($keys['lease']);
        $f->check($result->getStatusCode()===200,'Lease valid');
        return json_decode($result->getContent(),true,8,JSON_THROW_ON_ERROR);
    };
    $pin=$load();
    $f->check($pin['recipient']===$viewer->source && count($pin)===4 && $load()===$pin,'Pinning, safe retry, no secret');
    $identity=new BearerIdentity($store);
    $host=$identity->authenticate($request($keys['host']),'api');
    $session=$identity->authenticate($request($keys['session']),'mcp');
    $f->check($host && $session && !$identity->authenticate($request($keys['lease']),'api'),'Distinct scopes');
    $f->sql("UPDATE access_context SET expires_at=now()-interval '1 minute' WHERE id IN (?,?)",[$host,$session]);
    $f->check(!$identity->authenticate($request($keys['host']),'api'),'Expired host denied');
    $again=$load();
    $f->check($again['contact']===$pin['contact'] && $again['instance']===$pin['instance']
        && $identity->authenticate($request($keys['host']),'api')===$host && $again['until']>time()+86000,'Automatic renewal after sleep');
    $mobile=$call(\Sowapps\SoHub\Protocol\Operation::Send, [
        'target'=>['kind'=>'contact_point','id'=>$pin['contact']], 'content'=>$text('Synthetic phone message')],202);
    // The test transport replaces TLS only. Exercise the real edge header, API, MCP, DB and receipts.
    $previous=getenv('SOHUB_FORGE_EDGE_AUTH');
    putenv('SOHUB_FORGE_EDGE_AUTH=1');
    $proc=proc_open(['python3','-IB','tests/workstation.py','--fixture'],[['pipe','r'],['pipe','w'],STDERR],$pipes);
    try {
        fwrite($pipes[0],json_encode([$keys,$mobile['id']])."\n");
        while (($line=fgets($pipes[1]))!==false) {
            [$hostName,$method,$path,$body,$headers]=json_decode($line,true,32,JSON_THROW_ON_ERROR);
            $server=[];
            foreach ($headers as $name=>$value) {
                if ($name==='Authorization') continue; // Consumed by the synthetic outer gateway.
                $server[$name==='Content-Type'?'CONTENT_TYPE':'HTTP_'.strtoupper(str_replace('-','_',$name))]=$value;
            }
            $req=Request::create('https://'.$hostName.$path,$method,[],[],[],$server,$body??'');
            $response=match($path) {
                '/mcp'=>$mcp->handle($req),
                '/api/v1/workstation/lease'=>$route->handle($req,BearerIdentity::workstation($req)),
                default=>$api->handle($req),
            };
            $status=$response->getStatusCode();
            if ($status>=400) echo "Synthetic $method $path failed ($status)\n";
            fwrite($pipes[0],json_encode([$status,$response->getContent()])."\n");
        }
    } finally {
        putenv($previous===false?'SOHUB_FORGE_EDGE_AUTH':'SOHUB_FORGE_EDGE_AUTH='.$previous);
        fclose($pipes[0]);
        fclose($pipes[1]);
        $result=proc_close($proc);
    }
    $f->check($result===0 && (int)$f->sql('SELECT count(*) FROM message WHERE in_reply_to=?',[$mobile['id']])->fetchColumn()===3,
        'One message, one reply and two interactive responses');
    $f->sql("UPDATE access_context SET revoked_at=now() WHERE id=?",[$session]);
    $f->check($refresh($keys['lease'])->getStatusCode()===403,'Withdrawal prevents renewal');
    echo "Dedicated workstation enrollment and lease renewal passed.\n";
})();
