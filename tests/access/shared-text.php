<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Application\{SharedText, TextReader};
use Sowapps\SoHub\Http\{SharedText as Endpoint, Web};
use Sowapps\SoHub\Infrastructure\{CurrentAccess, Database, SharedTextGrants};
use Symfony\Component\HttpFoundation\Request;

(function () use ($db,$f,$origin,$phone,$north,$definitions): void {
    $store = new Database($db);
    $folders = new SharedTextGrants($store,new CurrentAccess($store));
    $reader = new class implements TextReader {
        public array $reads = [];
        public ?Closure $interrupt = null;
        public string $text = '<b>Plain text</b>';
        public function read(string $profile, string $host, string $definition, string $relative): ?string
        {
            $this->reads[] = [$profile,$host,$definition,$relative];
            if ($this->interrupt) ($this->interrupt)();
            return $this->text;
        }
    };
    $viewer = new SharedText($f->registry,$folders,$reader);
    $endpoint = new Endpoint($f->registry,$f,$viewer);
    $profile = $f->id('inspect.target');
    $contact = $f->id('agent.point');
    $link = './docs/guide.md';
    $sent = $f->api('phone','messages.send.v1',202,$f->write('viewer',"[Guide]($link)"));
    $message = $sent['result']['id'];
    $headers = ['HTTP_X_SOHUB_VIEW'=>$phone,'HTTP_ORIGIN'=>$origin,
        'HTTP_AUTHORIZATION'=>'Bearer test-web-phone','CONTENT_TYPE'=>'application/json'];
    $body = compact('contact','message','link');
    $read = static fn ($extra=[], $override=[], $method='POST') => $endpoint->handle(Request::create(
        $origin.'/app/shared-text',$method,server:$override+$headers,content:json_encode($extra+$body,JSON_THROW_ON_ERROR)));
    $share = fn () => $f->sql('INSERT INTO shared_text_grant
        (context_id,contact_id,profile_id,host_id,definition,profile_revision) VALUES (?,?,?,?,?,1)',
        [$phone,$contact,$profile,$north,$definitions[$north]]);
    $f->check($read()->getStatusCode()===404 && !$reader->reads,'Listing does not authorize file reads');
    $share();
    $screen = fn ($installed) => (new Web($f->registry,$f,$origin,sharedText:$installed))->handle(
        Request::create($origin.'/app/','GET',server:$headers))->getContent();
    $f->check(!str_contains($screen(false),'shared-text.js') && str_contains($screen(true),'shared-text.js'),
        'File actions require an installation');
    $f->check($read([],['HTTP_ORIGIN'=>'https://other.test'])->getStatusCode()===403
        && $read([],['HTTP_X_SOHUB_VIEW'=>$f->id('other')])->getStatusCode()===403
        && $read([],[],'GET')->getStatusCode()===400 && $read(['write'=>true])->getStatusCode()===400,
        'Origin, live view and closed envelope');
    foreach ([['link'=>'../guide.md'],['link'=>'other.md'],['message'=>$f->id('other')],
        ['contact'=>$f->id('other.point')]] as $wrong) {
        $f->check($read($wrong)->getStatusCode()===404,'Only the exact shared target and visible message');
    }
    $f->check(!$reader->reads,'Denied calls never reach a reader');
    $response = $read();
    $f->check($response->getStatusCode()===200 && $response->headers->hasCacheControlDirective('no-store')
        && json_decode($response->getContent(),true)===['text'=>$reader->text]
        && $reader->reads===[[$profile,$north,$definitions[$north],'docs/guide.md']],
        'A relative link reads exactly one installed document as inert data');
    $reader->text = "bad\0bytes";
    $f->check($read()->getStatusCode()===404,'A substitute cannot expose binary data');
    $reader->text = 'withdrawn';
    $reader->interrupt = function () use ($f,$phone,$profile,$share): void {
        $f->sql('DELETE FROM shared_text_grant WHERE context_id=? AND profile_id=?',[$phone,$profile]);
        $share();
    };
    $withdrawn = $read();
    $f->check($withdrawn->getStatusCode()===404 && $withdrawn->getContent()==='',
        'Revocation and regrant during a read cannot disclose the original bytes');
    $reader->interrupt = null;
    $f->sql('UPDATE launch_profile SET revision=2 WHERE id=?',[$profile]);
    $f->check($read()->getStatusCode()===404,'Revised profile invalidates the grant');
    $f->sql('UPDATE launch_profile SET revision=1 WHERE id=?',[$profile]);
    $f->sql('DELETE FROM launch_access WHERE context_id=? AND profile_id=?',[$phone,$profile]);
    $f->sql('INSERT INTO launch_access (context_id,profile_id) VALUES (?,?)',[$phone,$profile]);
    $f->check($read()->getStatusCode()===404 && count($reader->reads)===3,
        'A fresh listing grant does not restore withdrawn text access');
})();
