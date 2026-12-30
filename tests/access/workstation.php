<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Application\ImageStorage;
use Sowapps\SoHub\Infrastructure\{BearerIdentity, Database, ImageStore, WorkstationGrant, WorkstationInbox};
use Sowapps\SoHub\Http\{Images, Workstation, WorkstationIntake};
use Sowapps\SoHub\Protocol\{Fault, Operation};
use Symfony\Component\HttpFoundation\Request;

(function () use ($f,$db,$call,$api,$mcp,$text,$enroll) {
    $store = new Database($db);
    $viewer = $f->registry->view($f->id('phone'));
    $lease = new WorkstationGrant($store,$viewer->source);
    foreach (['lease','host','session'] as $name) {
        $keys[$name] = 'sh_'.bin2hex(random_bytes(32));
        $prints[$name] = hash('sha256',$keys[$name]);
    }
    $inbox = new WorkstationInbox($store);
    $intake = new WorkstationIntake($inbox, true);
    require __DIR__.'/workstation-request.php';
    try {
        $lease->provision($f->registry,$viewer->id,'Workstation',$prints);
        throw new RuntimeException('Duplicate enrollment accepted');
    } catch (Fault) {}
    $files = new class implements ImageStorage {
        private array $data = [];
        public function enabled(): bool { return true; }
        public function write(string $id, int $offset, string $chunk, bool $create): void { $this->data[$id]=$chunk; }
        public function read(string $id): string { return $this->data[$id]; }
        public function delete(string $id): bool { unset($this->data[$id]); return true; }
    };
    $route = new Workstation($lease, $files);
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
    $reader=new Images($store,$identity,'api',$files);
    $host=$identity->authenticate($request($keys['host']),'api');
    $session=$identity->authenticate($request($keys['session']),'mcp');
    $f->check($host && $session && !$identity->authenticate($request($keys['lease']),'api'),'Distinct scopes');
    $f->sql("UPDATE access_context SET expires_at=now()-interval '1 minute' WHERE id IN (?,?)",[$host,$session]);
    $f->check(!$identity->authenticate($request($keys['host']),'api'),'Expired host denied');
    $again=$load();
    $f->check($again['contact']===$pin['contact'] && $again['instance']===$pin['instance']
        && $identity->authenticate($request($keys['host']),'api')===$host && $again['until']>time()+86000,'Automatic renewal after sleep');
    // The test transport replaces TLS only. Exercise the real edge header, API, MCP, DB and receipts.
    $peerHost=$call(Operation::Enroll,$enroll)['credential'];
    $peer=$call(Operation::Register, ['name'=>'Channel peer','valid_until'=>$enroll['valid_until'],
        'instance'=>$f->id('workstation.peer'),'sharing'=>true,'outbound'=>true],bearer:$peerHost);
    $audit=getenv('SOHUB_AUDIT_KEY_FILE');
    $temporary=tmpfile();
    fwrite($temporary,random_bytes(32));
    fflush($temporary);
    putenv('SOHUB_AUDIT_KEY_FILE='.stream_get_meta_data($temporary)['uri']);
    $previous=getenv('SOHUB_FORGE_EDGE_AUTH');
    putenv('SOHUB_FORGE_EDGE_AUTH=1');
    $proc=proc_open(['python3','-IB','tests/workstation.py','--fixture'],[['pipe','r'],['pipe','w'],STDERR],$pipes);
    try {
        fwrite($pipes[0],json_encode($keys)."\n");
        while (($line=fgets($pipes[1]))!==false) {
            $frame=json_decode($line,true,32,JSON_THROW_ON_ERROR);
            if ($frame===['opened']) {
                $first=$call(Operation::Inbox,['contact_point_id'=>$pin['contact']])['items'];
                $f->check(count($first)===1 && str_starts_with($first[0]['text'],'Bonjour'),
                    'Phone receives a first contact without ever sending a mobile message');
                $photo=file_get_contents(__DIR__.'/../../web/icon-192.png');
                $image=$f->id('channel.photo');
                $store->transaction(fn () => (new ImageStore($store,$files))->append($viewer,$image,$pin['contact'],
                    hash('sha256',$photo),strlen($photo),0,$photo));
                $mobile=$call(Operation::Send, [
                    'target'=>['kind'=>'contact_point','id'=>$pin['contact']],
                    'content'=>$text('Synthetic phone message')+['images'=>[$image]]],202);
                fwrite($pipes[0],json_encode($mobile['id'])."\n");
                continue;
            }
            if ($frame===['answer']) {
                $catalog=$call(Operation::Actions,['contact_point_id'=>$pin['contact']]);
                $f->check(array_column($catalog['actions'],'key')===['report'],'The phone sees the workstation action');
                $question=null;
                foreach ($call(Operation::Inbox,['contact_point_id'=>$pin['contact']])['items'] as $item) {
                    $call(Operation::Receive,['delivery_id'=>$item['id']],revision:$item['revision']);
                    if ($item['text']==='Choose a color') $question=$item['message_id'];
                }
                $f->check($question!==null,'The workstation question reached its paired phone');
                $selection=['in_reply_to'=>$question,'content'=>$text('Color: "Blue"')+
                    ['answers'=>[['id'=>'color','values'=>['Blue']]]]];
                $selected=$call(Operation::Send,$selection,202);
                $call(Operation::Send,$selection,409);
                $f->sql("UPDATE access_context SET expires_at=now()-interval '1 minute' WHERE id IN (?,?)",[$host,$session]);
                fwrite($pipes[0],json_encode([$question,$selected['id']])."\n");
                continue;
            }
            if ($frame===['grant']) {
                $allowed=$f->registry->dialogues($viewer->id,(object)['action'=>'allow','first'=>$pin['contact'],
                    'second'=>$peer['contact_point_id']]);
                $dialogue=$allowed['items'][0]['id'];
                $notice=$f->registry->call($peer['id'],Operation::PeerSend,(object)[
                    'request_id'=>$f->id('channel.peer.message'),'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',time()+120),
                    'input'=>(object)['dialogue_id'=>$dialogue,'text'=>'Peer data only']])->result['id'];
                fwrite($pipes[0],json_encode([$dialogue,$peer['contact_point_id'],$notice])."\n");
                continue;
            }
            if ($frame===['sleep']) {
                $f->sql("UPDATE agent_dialogue_message SET created_at=now()-interval '3 days' WHERE id=?",[$notice]);
                $f->sql("UPDATE access_context SET expires_at=now()-interval '2 days' WHERE id IN (?,?)",[$host,$session]);
                $f->check(!$identity->authenticate($request($keys['session']),'mcp'),'Expired before the first peer list');
                fwrite($pipes[0],"true\n");
                continue;
            }
            if ($frame===['awake']) {
                $f->check($identity->authenticate($request($keys['session']),'mcp')===$session
                    && $identity->authenticate($request($keys['host']),'api')===$host, 'Renewed the original pair');
                $other=$call(Operation::Register, ['name'=>'Channel peer','valid_until'=>$enroll['valid_until'],
                    'instance'=>$f->id('workstation.other'),'sharing'=>true,'outbound'=>true],bearer:$peerHost);
                $query=(object)['dialogue_id'=>$dialogue,'receipts'=>true];
                try {
                    $f->registry->call($other['id'],Operation::Peers,$query);
                    throw new RuntimeException('Another contact with the same label read the conversation');
                } catch (Fault $error) {
                    $f->check($error->reason==='not_found','Third contact refused');
                }
                $f->check(!$f->sql('SELECT requested_at FROM agent_dialogue_message WHERE id=?',[$notice])->fetchColumn(),
                    'Notice, renewal, grant list, activity and refused request leave no receipt');
                fwrite($pipes[0],"true\n");
                continue;
            }
            if ($frame===['withdraw']) {
                $sent=$f->registry->call($peer['id'],Operation::Peers,$query)->result['messages'];
                $f->check($sent[0]['id']===$notice && isset($sent[0]['requested_at'])
                    && $sent[1]['in_reply_to']===$notice,'Original sender sees request and linked answer after sleep');
                $f->registry->dialogues($viewer->id,(object)['action'=>'revoke','dialogue_id'=>$dialogue]);
                $history=$f->registry->dialogues($viewer->id,(object)['action'=>'read','dialogue_id'=>$dialogue]);
                $f->check(count($history['messages'])===2 && $history['messages'][1]['in_reply_to']===$notice,
                    'One private reply to its exact grant');
                fwrite($pipes[0],"true\n");
                continue;
            }
            if ($frame===['permission']) {
                foreach ($call(Operation::Inbox,['contact_point_id'=>$pin['contact']])['items'] as $entry) {
                    $call(Operation::Receive,['delivery_id'=>$entry['id']],revision:$entry['revision']);
                }
                $cards=array_values(array_filter($call(Operation::History,['contact_point_id'=>$pin['contact']])['items'],
                    fn ($item) => str_starts_with($item['content']['form'][0]['id'] ?? '', 'sohub_read_once_')));
                $f->check(count($cards)===1,'Only one optional permission card');
                $field=$cards[0]['content']['form'][0];
                $f->check($field['kind']==='single' && $field['options']===['Autoriser une fois','Refuser'],
                    'The read permission has no GO or free-text decision');
                $decision=['in_reply_to'=>$cards[0]['id'],'content'=>$text('Lecture ponctuelle: "Refuser"')+
                    ['answers'=>[['id'=>$field['id'],'values'=>['Refuser']]]]];
                $call(Operation::Send,$decision,202);
                $call(Operation::Send,$decision,409);
                fwrite($pipes[0],"true\n");
                continue;
            }
            [$hostName,$method,$path,$body,$headers]=$frame;
            $server=[];
            foreach ($headers as $name=>$value) {
                if ($name==='Authorization') continue; // Consumed by the synthetic outer gateway.
                $server[$name==='Content-Type'?'CONTENT_TYPE':'HTTP_'.strtoupper(str_replace('-','_',$name))]=$value;
            }
            $req=Request::create('https://'.$hostName.$path,$method,[],[],[],$server,$body??'');
            $response=str_starts_with($path,'/api/v1/images/') ? $reader->handle($req) : match($path) {
                '/mcp'=>$mcp->handle($req),
                WorkstationIntake::PATH=>$intake->handle($req),
                '/api/v1/workstation/lease'=>$route->handle($req,BearerIdentity::workstation($req)),
                default=>$api->handle($req),
            };
            $status=$response->getStatusCode();
            if ($status>=400) echo "Synthetic $method ".strtok($path,'?')." failed ($status)\n";
            $binary=$response->headers->get('Content-Type')==='application/octet-stream';
            fwrite($pipes[0],json_encode([$status,$binary ? base64_encode($response->getContent())
                : $response->getContent(),$binary])."\n");
        }
    } finally {
        putenv($previous===false?'SOHUB_FORGE_EDGE_AUTH':'SOHUB_FORGE_EDGE_AUTH='.$previous);
        putenv($audit===false?'SOHUB_AUDIT_KEY_FILE':'SOHUB_AUDIT_KEY_FILE='.$audit);
        fclose($temporary);
        fclose($pipes[0]);
        fclose($pipes[1]);
        $result=proc_close($proc);
    }
    $f->check($result===0 && (int)$f->sql('SELECT count(*) FROM message WHERE in_reply_to=?',[$mobile['id']])->fetchColumn()===3,
        'One message, one reply and two interactive responses');
    $f->check(isset($selected) && (int)$f->sql('SELECT count(*) FROM message WHERE in_reply_to=? AND source_id=?',
        [$selected['id'],$pin['contact']])->fetchColumn()===1,'One reply to the answer from the same workstation after wake');
    $f->check((int)$f->sql("SELECT count(*) FROM message WHERE source_id=? AND target_id=? AND in_reply_to IS NULL
        AND NOT jsonb_exists(content,'form')",
        [$pin['contact'],$viewer->source])->fetchColumn()===1,'Exactly one unprompted introduction through restart and renewal');
    $load();
    $f->check(!$f->sql("SELECT capabilities @> '[\"image.receive.v1\"]'::jsonb FROM contact_point WHERE id=?",
        [$pin['contact']])->fetchColumn(),'A legacy client withdraws photo support at renewal');
    $f->sql("UPDATE access_context SET revoked_at=now() WHERE id=?",[$session]);
    $f->check($refresh($keys['lease'])->getStatusCode()===403,'Withdrawal prevents renewal');
    echo "Dedicated workstation enrollment and lease renewal passed.\n";
})();
