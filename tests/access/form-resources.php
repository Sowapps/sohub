<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Application\FormAttachment;
use Sowapps\SoHub\Http\FormResources;
use Sowapps\SoHub\Infrastructure\{Database, FilesystemImages, FormFiles};
use Sowapps\SoHub\Protocol\{Operation, Fault};
use Symfony\Component\HttpFoundation\Request;

$dir=sys_get_temp_dir().'/sohub-form-'.bin2hex(random_bytes(12));
mkdir($dir,0700);
$before=getenv('SOHUB_IMAGE_DIR');
putenv('SOHUB_IMAGE_DIR='.$dir);
try {
    $store = new Database($db);
    $files = new FilesystemImages();
    $webFiles = new FormResources($store,$f,'web',$files);
    $sessionFiles = new FormResources($store,$identity,'api',$files);
    $browser = function (string $path, string $method, int $status, string $body='', array $headers=[], string $who='phone')
        use ($webFiles,$f,$origin) {
        $response=$webFiles->handle(Request::create($origin.'/app/form-'.$path,$method,server:$headers+[
            'HTTP_X_SOHUB_VIEW'=>$f->id($who),'HTTP_AUTHORIZATION'=>'Bearer test-web-'.$who,
            'CONTENT_TYPE'=>'application/json','HTTP_ORIGIN'=>$origin],content:$body));
        $f->check($response->getStatusCode()===$status,$method.' '.$path.' expected '.$status.' got '.$response->getStatusCode());
        return $response->getContent();
    };
    $browser('drafts/'.$previewCard['id'],'GET',409);
    $id=$f->id('test.upload');
    $filePath='files/'.$id;
    $readFile = fn ($file, $token, array $fields=[]) => $sessionFiles->handle(Request::create($origin.'/api/v1/form-files/'.$file,'GET',
        server:['HTTP_AUTHORIZATION'=>'Bearer '.$token]+$fields));
    $read = fn ($token, array $fields=[]) => $readFile($id,$token,$fields);
    $bytes="Line 1\nLine 2\n";
    $headers=['CONTENT_TYPE'=>'application/octet-stream','HTTP_X_SOHUB_NAME'=>'Notes%20de%20test.log',
        'HTTP_X_SOHUB_MEDIA'=>'text/plain','HTTP_X_SOHUB_TARGET'=>$room,'HTTP_X_SOHUB_DIGEST'=>hash('sha256',$bytes),
        'HTTP_X_SOHUB_SIZE'=>strlen($bytes),'HTTP_X_SOHUB_OFFSET'=>0];
    $head=substr($bytes,0,3);
    // Refused uploads must leave no row behind.
    $limit=$f->id('limit.upload');
    $limitPath='files/'.$limit;
    $stored=fn () => (bool)$f->sql('SELECT 1 FROM form_file WHERE id=?',[$limit])->fetchColumn();
    $browser($limitPath,'POST',400,$bytes.'x',$headers);
    $browser($limitPath,'POST',400,str_repeat('x',1048577),['HTTP_X_SOHUB_SIZE'=>FormAttachment::LIMIT]+$headers);
    // Recipient compatibility: the target must advertise device sending and keep a bound session.
    $capabilities=$f->sql('SELECT capabilities FROM contact_point WHERE id=?',[$room])->fetchColumn();
    $f->sql("UPDATE contact_point SET capabilities=capabilities - 'send.device.v1' WHERE id=?",[$room]);
    $browser($limitPath,'POST',404,$head,$headers);
    $f->sql('UPDATE contact_point SET capabilities=? WHERE id=?',[$capabilities,$room]);
    $instance=$f->sql('SELECT instance_id FROM host_binding WHERE target_id=? AND revoked_at IS NULL',[$room])->fetchColumn();
    $rebind=fn (string $value) => $f->sql('UPDATE host_binding SET instance_id=? WHERE target_id=? AND revoked_at IS NULL',
        [$value,$room]);
    $rebind($f->id('stale.instance'));
    $browser($limitPath,'POST',404,$head,$headers);
    $rebind($instance);
    $f->check(!$stored(),'Refused uploads are not recorded');
    // Organization quotas, filled with synthetic rows that are removed afterwards.
    $fill=fn (int $count, int $size) => $f->sql("INSERT INTO form_file
        (id,organization_id,owner_id,source_id,target_id,instance_id,storage_id,filename,size_bytes,digest,media)
        SELECT gen_random_uuid(),?,?,?,?,gen_random_uuid(),gen_random_uuid(),'quota',?,'quota','text/plain'
        FROM generate_series(1,?)",[$f->id('home'),$f->id('person'),$room,$room,$size,$count]);
    $unfill=fn () => $f->sql("DELETE FROM form_file WHERE digest='quota'");
    foreach ([[1024,1],[32,FormAttachment::LIMIT]] as [$count,$size]) {
        $fill($count,$size);
        $browser($limitPath,'POST',409,$head,$headers);
        $f->check(!$stored(),'A full quota records nothing');
        $unfill();
    }
    // One slot left: the 1024th file is accepted.
    $fill(1023,1);
    $browser($limitPath,'POST',200,$head,$headers);
    $unfill();
    $browser($limitPath,'DELETE',204);
    $browser($filePath,'POST',403,$head,['HTTP_ORIGIN'=>'https://another.test']+$headers);
    $browser($filePath,'POST',400,$head,['HTTP_X_SOHUB_NAME'=>'..%2fother']+$headers);
    $browser($filePath,'POST',400,$head,['HTTP_X_SOHUB_SIZE'=>8388609]+$headers);
    $browser($filePath,'POST',400,$head,['HTTP_X_SOHUB_MEDIA'=>'text/html']+$headers);
    $browser($filePath,'POST',200,$head,$headers);
    $f->check($browser($filePath,'POST',200,$head,$headers)==='{"offset":3}','Resume after a lost receipt');
    $browser($filePath,'GET',404);
    $tail=['HTTP_X_SOHUB_OFFSET'=>3]+$headers;
    $browser($filePath,'POST',400,str_repeat('x',strlen($bytes)-3),$tail);
    $browser($filePath,'POST',200,substr($bytes,3),$tail);
    $f->check($browser($filePath,'GET',200)===$bytes,'Preview bytes');
    $browser($filePath,'GET',404,who:'other');
    $f->check($read($enabled['credential'])->getStatusCode()===404,'Session cannot read before submission');
    $drop='files/'.$f->id('file.drop');
    $browser($drop,'POST',200,$bytes,$headers);
    $browser($drop,'DELETE',204);
    $browser($drop,'GET',404);

    foreach ([['application/pdf',"%PDF-1.6\n%%EOF"],['image/png',file_get_contents(__DIR__.'/../../web/icon-192.png')]] as [$type,$data]) {
        (new FormAttachment('sample',$type,hash('sha256',$data),strlen($data)))->verify($data);
        try {
            (new FormAttachment('wrong',$type,hash('sha256','text'),4))->verify('text');
            throw new RuntimeException('Invalid signature accepted');
        } catch (Fault $fault) {
            $f->check($fault->status===400,'Refuse incorrect media');
        }
    }
    $askedFile=$ask('evidence',[['id'=>'log','kind'=>'file','required'=>true,'label'=>'Report']]);
    $draft='drafts/'.$askedFile['id'];
    $browser($draft,'GET',404);
    $deliver();
    $initial=['revision'=>0,'step'=>1,'values'=>['log'=>[$id]]];
    $browser($draft,'POST',400,json_encode(['values'=>['go'=>['GO']]]+$initial));
    $browser($draft,'POST',200,json_encode($initial));
    $browser($draft,'GET',404,who:'other');
    // Independent web session with the same verified contact and fresh rights.
    $f->sql("UPDATE access_context SET channel='web',source_id=? WHERE id=?",[$phonePoint,$f->id('limited')]);
    foreach ([Operation::Contacts,Operation::History,Operation::Send] as $op) $grant('limited',$op);
    $browser($draft,'GET',404,who:'limited');
    $f->sql('INSERT INTO allowed_contact VALUES (?,?,?)',[$f->id('home'),$f->id('limited'),$room]);
    $resumed=json_decode($browser($draft,'GET',200,who:'limited'),true);
    $f->check($resumed['revision']===1 && $resumed['draft']['values']===$initial['values'],'Second screen resumes');
    $browser($draft,'POST',200,json_encode(['revision'=>1,'step'=>'review']+$initial),who:'limited');
    $browser($draft,'POST',409,json_encode(['revision'=>1]+$initial));
    $f->sql('DELETE FROM allowed_contact WHERE context_id=?',[$f->id('limited')]);
    $browser($draft,'GET',404,who:'limited');
    // Two genuinely distinct registered devices. No conversation or agent grant on the PC.
    $pc=$f->id('deskpoint');
    $desktop=$f->id('desktop');
    $f->sql("INSERT INTO device (id,organization_id,owner_id,name) VALUES (?,?,?,'Desktop')",
        [$desktop,$f->id('home'),$f->id('person')]);
    $f->sql("INSERT INTO contact_point (id,organization_id,actor_id,device_id,instance_id,name)
        VALUES (?,?,?,?,?,'PC')",[$pc,$f->id('home'),$f->id('person'),$desktop,$f->id('desk-run')]);
    $f->sql("UPDATE access_context SET source_id=? WHERE id=?",[$pc,$f->id('limited')]);
    $f->sql("INSERT INTO allowed_device VALUES (?,?,?)",[$f->id('home'),$f->id('limited'),$desktop]);
    $list=fn()=>json_decode($browser('continuations','GET',200,who:'limited'),true)['items'];
    $f->check(!$list(),'Draft stays private by default');
    $right=['revision'=>2,'share'=>true];
    $browser($draft,'POST',200,json_encode($right));
    $continue='continuations/'.$list()[0]['id'];
    $browser($continue,'GET',404,who:'other');
    $browser($continue,'GET',404);
    $view=json_decode($browser($continue,'GET',200,who:'limited'),true);
    $f->check($view['draft']['values']===$initial['values'] && !isset($view['message']),'Only draft and schema cross devices');
    $browser($continue,'POST',403,json_encode(['revision'=>2,'share'=>true]),who:'limited');
    $browser($continue,'POST',403,json_encode(['revision'=>2,'step'=>1,'values'=>['log'=>[]]]),who:'limited');
    $browser($continue,'POST',200,json_encode(['revision'=>2,'step'=>1,'values'=>(object)[]]),who:'limited');
    $browser($draft,'POST',409,json_encode($right));
    $browser($draft,'POST',200,json_encode(['revision'=>3,'share'=>false]));
    $browser($continue,'GET',404,who:'limited');
    $browser($draft,'POST',200,json_encode(['revision'=>3,'share'=>true]));
    $f->sql("UPDATE form_draft SET share_until=now() WHERE resource_id=?",[$askedFile['id']]);
    $f->check(!$list(),'Expired continuation is inaccessible');
    $browser($draft,'POST',200,json_encode(['revision'=>3,'share'=>true]));
    $f->sql("DELETE FROM allowed_device WHERE context_id=? AND device_id=?",[$f->id('limited'),$f->id('mobile')]);
    $f->check(!$list(),'Removing the original pairing closes continuation on PC');
    $answers=fn ($file) => $reply($askedFile['id'],[['id'=>'log','values'=>[$file]]],'Report: "'.$file.'"');
    require __DIR__.'/documents.php';
    $call(Operation::Send,$answers($f->id('file.drop')),404);
    $recorded=$call(Operation::Send,$answers($id),202);
    $call(Operation::Send,$answers($id),409);
    $browser($draft,'GET',409);
    $browser($filePath,'DELETE',403);
    $f->check(!$f->sql('SELECT 1 FROM form_draft WHERE resource_id=?',[$askedFile['id']])->fetchColumn(),'Answer clears draft');
    $response=$read($enabled['credential']);
    $f->check($response->getStatusCode()===200 && $response->getContent()===$bytes
        && $response->headers->get('X-SoHub-Digest')===hash('sha256',$bytes),'Bound session reads submitted evidence');
    $f->check($read($shared['credential'])->getStatusCode()!==200,'Another session cannot read');
    $resume=['HTTP_X_SOHUB_ANSWER'=>$recorded['id'],'HTTP_X_SOHUB_OFFSET'=>(string)strlen($head),
        'HTTP_X_SOHUB_DIGEST'=>$response->headers->get('X-SoHub-Digest')];
    $suffix=$read($enabled['credential'],$resume);
    $f->check($suffix->getStatusCode()===200 && $head.$suffix->getContent()===$bytes
        && $suffix->headers->get('X-SoHub-Answer')===$recorded['id']
        && $suffix->headers->get('X-SoHub-Offset')===(string)strlen($head)
        && $suffix->headers->get('X-SoHub-Size')===(string)strlen($bytes),
        'Recover the exact answer suffix and complete binary after interruption');
    foreach (['0','-1',(string)strlen($bytes),'1.5'] as $bad) {
        $f->check($read($enabled['credential'],['HTTP_X_SOHUB_OFFSET'=>$bad]+$resume)->getStatusCode()===400,
            'Invalid suffix rejected');
    }
    $f->check($read($enabled['credential'],['HTTP_X_SOHUB_DIGEST'=>str_repeat('0',64)]+$resume)->getStatusCode()===400
        && $read($enabled['credential'],['HTTP_X_SOHUB_ANSWER'=>$askedFile['id']]+$resume)->getStatusCode()===404
        && $read($shared['credential'],$resume)->getStatusCode()!==200, 'No changed bytes, parent or recipient');
    $rebind($f->id('replacement.file.instance'));
    $f->check($read($enabled['credential'],$resume)->getStatusCode()!==200,'A replacement instance cannot resume');
    $rebind($instance);
    // A repeatable action uses the same controls and remains pinned to the reviewed revision.
    $actionFile=$f->id('action.upload');
    $browser('files/'.$actionFile,'POST',200,$bytes,$headers);
    $action=$call(Operation::Declare,['key'=>'incident','title'=>'Report incident','version'=>1,
        'description'=>'Attach a log','cancellable'=>true,
        'form'=>[['id'=>'log','kind'=>'file','required'=>true,'label'=>'Report']]],202,bearer:$enabled['credential']);
    $route='drafts/'.$action['id'].'?kind=action&contact='.$room.'&revision=1';
    $content=['revision'=>0,'step'=>1,'values'=>['log'=>[$actionFile]]];
    $browser($route,'POST',200,json_encode($content));
    $f->sql("INSERT INTO allowed_device VALUES (?,?,?)",[$f->id('home'),$f->id('limited'),$f->id('mobile')]);
    $browser($route,'POST',200,json_encode(['revision'=>1,'share'=>true]));
    $f->check(count($list())===1,'The PC can continue a draft for the selected action revision');
    $f->check(json_decode($browser($route,'GET',200),true)['draft']['values']===$content['values'],'Action draft');
    $start=['action_id'=>$action['id'],'version'=>1,'contact_point_id'=>$room,
        'answers'=>[['id'=>'log','values'=>[$actionFile]]]];
    $task=$call(Operation::Execute,$start,202,revision:1);
    $f->check(!$list(),'One accepted task clears the draft across devices');
    $browser($route,'GET',409);
    $call(Operation::Execute,$start,409,revision:1);
    $f->check($f->sql('SELECT reference_id FROM form_file WHERE id=?',[$actionFile])->fetchColumn()===$task['id'],
        'File belongs to this task alone');
    $f->sql('UPDATE form_file SET expires_at=now() WHERE id=?',[$actionFile]);
    $f->sql('UPDATE form_file SET expires_at=now() WHERE id=?',[$id]);
    $f->check($read($enabled['credential'])->getStatusCode()===404,'Expired evidence unavailable');
    (new FormFiles($store,$files))->purge();
    $f->check(!glob($dir.'/*'),'Expired and discarded bytes removed');
} finally {
    putenv($before===false ? 'SOHUB_IMAGE_DIR' : 'SOHUB_IMAGE_DIR='.$before);
    foreach (glob($dir.'/*') as $path) unlink($path);
    rmdir($dir);
}
