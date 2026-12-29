<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Application\SavedCaptures as Captures;
use Sowapps\SoHub\Http\SavedCaptures;
use Sowapps\SoHub\Infrastructure\{BearerIdentity, SavedCaptures as CaptureStore};
use Sowapps\SoHub\Protocol\{Fault, Operation};
use Symfony\Component\HttpFoundation\Request;

(function () use ($f,$store,$active,$host,$contact,$origin,$png,$remove,$grant,$relay): void {
    $identity = new BearerIdentity($store);
    $captures = new CaptureStore($store);
    $api = new SavedCaptures($f->registry,$identity,'api',$captures);
    $web = new SavedCaptures($f->registry,$f,'web',$captures);
    $list = $f->id('saved.list');
    $photo = $f->id('saved.request');
    $image = $f->id('saved.image');
    $deny = $f->id('saved.deny');
    $url = $origin.'/api/v1/saved-captures/';
    $headers = ['HTTP_AUTHORIZATION'=>'Bearer '.$active['credential'],'CONTENT_TYPE'=>'application/json'];
    $ask = fn ($key,$body='{}') => $api->handle(Request::create($url.$key,$body===null ? 'GET' : 'POST',
        server:$headers,content:$body));
    $browser = fn ($key=null,$body=null,$actor='phone',$extra=[]) => $web->handle(Request::create(
        $origin.'/app/saved-captures'.($key ? '/'.$key : ''),$key ? 'POST' : 'GET',server:$extra+[
            'HTTP_ORIGIN'=>$origin,'HTTP_X_SOHUB_VIEW'=>$f->id($actor),'HTTP_X_SOHUB_CONTACT'=>$contact,
            'HTTP_AUTHORIZATION'=>'Bearer test-web-'.$actor,'CONTENT_TYPE'=>'application/json'],content:$body));
    $decode = fn ($r) => json_decode($r->getContent(),true,flags:JSON_THROW_ON_ERROR);
    $binary = ['CONTENT_TYPE'=>'image/png'];
    $intent = json_encode(['image_id'=>$image]);
    $items = ['items'=>[['id'=>$image,'at'=>1820000000000]]];

    foreach ([[$list,'DELETE'],[$list.'/more','GET'],['not-a-uuid','POST'],['','GET']] as [$suffix,$method]) {
        $f->check(!$identity->authenticate(Request::create($url.$suffix,$method,server:$headers),'api'),
            'Session credential denied outside exact saved capture paths and methods');
    }
    $f->check(!$identity->authenticate(Request::create($url.$list,'POST',server:[
        'HTTP_AUTHORIZATION'=>'Bearer '.$host['credential']]),'api'),'Host cannot impersonate session');
    $f->check($ask($list,'[]')->getStatusCode()===400 && $ask($list,'{"image_id":null}')->getStatusCode()===400
        && $ask($list,'{"contact":"other"}')->getStatusCode()===400,'No implicit image or caller-selected contact');
    $pending = $ask($list);
    $f->check($pending->getStatusCode()===202 && $decode($pending)===['status'=>'pending']
        && $ask($list)->getStatusCode()===202 && $ask($list,$intent)->getStatusCode()===404
        && $ask($photo,$intent)->getStatusCode()===429,'Identical polls only, one active request');
    $f->check($decode($browser())===['items'=>[['contact'=>$contact,'request'=>$list]]]
        && $decode($browser(actor:'other'))===['items'=>[]],'Only the exact owner sees the request');
    $hint=fn ($actor)=>(new Sowapps\SoHub\Http\Api($f->registry,$f,'web',saved:$captures))
        ->handle(Request::create($origin.'/app/v1/contacts.list.v1','GET',server:[
            'HTTP_X_SOHUB_VIEW'=>$f->id($actor),'HTTP_X_SOHUB_SAVED'=>'1',
            'HTTP_AUTHORIZATION'=>'Bearer test-web-'.$actor]))->headers->get('X-SoHub-Saved');
    $f->check($hint('phone')==='1' && $hint('other')===null, 'A routine read hints only the owning phone');
    $f->check($browser($list,'{"items":[]}','other')->getStatusCode()===404
        && $browser($list,'{"items":[]}',extra:['HTTP_X_SOHUB_VIEW'=>'wrong'])->getStatusCode()===403
        && $browser($list,'{"items":[]}',extra:['HTTP_ORIGIN'=>'https://wrong.test'])->getStatusCode()===403
        && $browser($list,'{"items":[]}',extra:['HTTP_X_SOHUB_CONTACT'=>$image])->getStatusCode()===404,
        'Another viewer, view header, origin or contact cannot answer');
    $f->check($browser($list,$png,extra:$binary)->getStatusCode()===400
        && $browser($list,'{"items":[{"id":"invalid","at":1}]}')->getStatusCode()===400
        && $browser($list,json_encode(['items'=>array_fill(0,51,$items['items'][0])]))->getStatusCode()===400,
        'Only bounded metadata in response to a list request');
    $f->check($browser($list,json_encode($items))->getStatusCode()===200,'First list accepted');
    $f->check($browser($list,'{"items":[]}')->getStatusCode()===404 && $ask($list,null)->getStatusCode()===404,
        'Duplicate list and image fetch refused');
    $answer=$decode($ask($list));
    $f->check($answer['status']==='ready' && count($answer['items'])===1 && $answer['items'][0]['id']===$image
        && $answer['items'][0]['at']===1820000000000 && $ask($list)->getStatusCode()===404,
        'The session reads the original list once');
    $f->check($hint('phone')===null,'No invitation to re-read a consumed request');
    $f->check($ask($photo,$intent)->getStatusCode()===202 && $ask($list)->getStatusCode()===404
        && $decode($browser())===['items'=>[['contact'=>$contact,'request'=>$photo,'image_id'=>$image]]],
        'Fresh single image request, no replay of the preceding list');
    $f->check($browser($photo,json_encode($items))->getStatusCode()===400
        && $browser($photo,'invalid',extra:$binary)->getStatusCode()===400
        && $browser($photo,str_repeat('x',1048577),extra:$binary)->getStatusCode()===400,
        'No list or malformed or oversized PNG for an image request');
    $remove();
    $f->check($decode($browser())===['items'=>[]] && $browser($photo,$png,extra:$binary)->getStatusCode()===404,
        'Revocation hides open requests and blocks a phone upload');
    $grant('phone',Operation::Configure);
    $f->check($browser($photo,$png,extra:$binary)->getStatusCode()===200
        && $decode($ask($photo,$intent))===['status'=>'ready'] && $ask($photo)->getStatusCode()===404,
        'Only the initial selector can poll a ready picture');
    $remove();
    $f->check($ask($photo,null)->getStatusCode()===404,'Lost browser permission before session retrieval');
    $grant('phone',Operation::Configure);
    $result = $ask($photo,null);
    $f->check($result->getContent()===$png && $result->headers->get('Content-Type')==='application/octet-stream'
        && $result->headers->hasCacheControlDirective('no-store') && $ask($photo,null)->getStatusCode()===404
        && $ask($photo,$intent)->getStatusCode()===404 && $browser($photo,$png,extra:$binary)->getStatusCode()===404
        && !$f->sql('SELECT 1 FROM saved_capture WHERE image IS NOT NULL OR items IS NOT NULL')->fetchColumn(),
        'Single non-cacheable download clears the bytes');
    $f->check($ask($deny)->getStatusCode()===202 && $browser($deny,'{"denied":true}')->getStatusCode()===200
        && $ask($deny)->getStatusCode()===404 && $browser($deny,'{"items":[]}')->getStatusCode()===404,
        'Browser denial is final for this request');
    $withdraw = fn ($actor='phone') => $web->handle(Request::create($origin.'/app/saved-captures','POST',
        server:['HTTP_ORIGIN'=>$origin,'HTTP_X_SOHUB_VIEW'=>$f->id($actor),'HTTP_X_SOHUB_CONTACT'=>$contact,
            'HTTP_AUTHORIZATION'=>'Bearer test-web-'.$actor,'CONTENT_TYPE'=>'application/json'],content:'{"withdraw":true}'));
    foreach (['pending','list','picture'] as $case) {
        $key=$f->id('withdraw.'.$case);
        $body=$case==='picture' ? $intent : '{}';
        $f->check($ask($key,$body)->getStatusCode()===202,'Created an exchange before local opt-out');
        if ($case==='list') $browser($key,json_encode($items));
        if ($case==='picture') $browser($key,$png,extra:$binary);
        $withdraw('other');
        $f->check($f->sql('SELECT state FROM saved_capture WHERE request_id=?',[$key])->fetchColumn()
            ===($case==='pending'?'pending':'ready'),'No effect on another owner');
        $f->check($withdraw()->getStatusCode()===200 && $ask($key,$body)->getStatusCode()===404
            && $ask($key,null)->getStatusCode()===404 && $browser($key,json_encode($items))->getStatusCode()===404,
            'Local opt-out discards the in-flight response and refuses late delivery');
    }
    $expired = $f->id('saved.expired');
    $ask($expired,$intent);
    $browser($expired,$png,extra:$binary);
    $f->sql("UPDATE saved_capture SET deadline=now()-interval '1 second'");
    $f->check($ask($expired,null)->getStatusCode()===404 && $ask($expired,$intent)->getStatusCode()===404,
        'Expired bytes cannot be claimed or revived');
    $relay->purge();
    $f->check(!$f->sql('SELECT 1 FROM saved_capture')->fetchColumn(),'Expired requests purged');

    $substitute = new class implements Captures {
        public function request(string $session,string $request,?string $image): ?array { return []; }
        public function take(string $session,string $request): string { throw Fault::hidden(); }
        public function waiting(string $viewer): bool { return false; }
        public function pending(string $viewer): array { throw Fault::hidden(); }
        public function withdraw(string $viewer,string $contact): void { throw Fault::hidden(); }
        public function answer(string $viewer,string $contact,string $request,?array $items,?string $png): void
        { throw Fault::hidden(); }
    };
    $alternate = new SavedCaptures($f->registry,$identity,'api',$substitute);
    $f->check($decode($alternate->handle(Request::create($url.$list,'POST',server:$headers,content:'{}')))
        ===['status'=>'ready','items'=>[]]
        && $alternate->handle(Request::create($url.$photo,'GET',server:$headers))->getStatusCode()===404,
        'The same route accepts a replacement yielding an empty list and honours its refusal');
    echo "Saved capture ownership, single use, revocation, substitution and purge passed.\n";
})();
