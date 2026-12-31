<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Http;

use Sowapps\SoHub\Application\{ChatDocument, FormAttachment, ImageStorage};
use Sowapps\SoHub\Infrastructure\{CurrentAccess, Database, FormDrafts, FormFiles, Services};
use Sowapps\SoHub\Protocol\Fault;
use Symfony\Component\HttpFoundation\{JsonResponse, Request, Response};
use Symfony\Component\Uid\Uuid;

final readonly class FormResources
{
    private const array HEADERS = ['Cache-Control'=>'no-store', 'X-Content-Type-Options'=>'nosniff',
        'Content-Security-Policy'=>"default-src 'none'; sandbox", 'Referrer-Policy'=>'no-referrer'];

    public function __construct(private Database $db, private IdentityProvider $identity,
        private string $channel, private ImageStorage $files) {}

    public function handle(Request $request): Response
    {
        try {
            $web = $this->channel==='web';
            $method = $request->getRealMethod();
            $id = $this->identity->authenticate($request,$this->channel);
            $headers = $request->headers;
            if (!$id || (!$web && $method!=='GET') || ($web && ($headers->get('X-SoHub-View')!==$id
                || ($method!=='GET' && $headers->get('Origin')!==$request->getSchemeAndHttpHost())))) throw Fault::denied();
            $path = $request->getPathInfo();
            $key = basename($path);
            $listing = $web && $path==='/app/form-continuations' && $method==='GET';
            if (!$listing && (!Uuid::isValid($key) || strlen($key)!==36 || strtolower($key)!==$key)) throw Fault::invalid();
            $access = new CurrentAccess($this->db);
            $this->db->transaction(fn () => $access->admit($id));
            $continuation = $web && $path==='/app/form-continuations/'.$key;
            if ($listing || $continuation || ($web && $path==='/app/form-drafts/'.$key)) {
                $update=null;
                if ($method==='POST') {
                    if ($headers->get('Content-Type')!=='application/json' || strlen($request->getContent())>65536) throw Fault::invalid();
                    $update=json_decode($request->getContent(),false,8);
                    if (!$update instanceof \stdClass) throw Fault::invalid();
                } elseif ($method!=='GET') throw Fault::denied();
                $store = new FormDrafts($this->db, Services::mailbox($this->db,$this->files));
                if ($listing || $continuation) {
                    $result=$this->db->transaction(fn () => $store->resume($access->current($id),$listing ? null : $key,$update));
                    return new JsonResponse($result,200,self::HEADERS);
                }
                $kind='message';
                $rev=0;
                $contact=null;
                if ($request->query->count()) {
                    $kind=$request->query->get('kind');
                    $contact=$request->query->get('contact','');
                    $rev=$request->query->getInt('revision');
                    if (!in_array($kind,['task','action'],true) || $rev<1 || !Uuid::isValid($contact)) throw Fault::invalid();
                }
                return new JsonResponse($this->db->transaction(fn () => $store->exchange(
                    $access->current($id),$key,$update,$kind,$rev,$contact)),200,self::HEADERS);
            }
            if ($path!==($web ? '/app/' : '/api/v1/').'form-files/'.$key || !$this->files->enabled()) throw Fault::hidden();
            $store = new FormFiles($this->db,$this->files);
            if ($method==='POST' && $headers->get('Content-Type')==='application/octet-stream') {
                $target=$headers->get('X-SoHub-Target','');
                if (!Uuid::isValid($target) || strlen($target)!==36) throw Fault::invalid();
                foreach (['X-SoHub-Size','X-SoHub-Offset'] as $name) {
                    if (!preg_match('/^[0-9]{1,8}$/D',$headers->get($name,''))) throw Fault::invalid();
                }
                $name=rawurldecode($headers->get('X-SoHub-Name',''));
                $media=$headers->get('X-SoHub-Media','');
                $digest=$headers->get('X-SoHub-Digest','');
                $size=(int)$headers->get('X-SoHub-Size');
                $file=$headers->all('X-SoHub-Document')===['1'] && $media===ChatDocument::MEDIA
                    ? new ChatDocument($name,$digest,$size) : new FormAttachment($name,$media,$digest,$size);
                $offset=$this->db->transaction(fn () => $store->append($access->current($id),$key,$target,$file,
                    (int)$headers->get('X-SoHub-Offset'),$request->getContent()));
                return new JsonResponse(['offset'=>$offset],200,self::HEADERS);
            }
            if (!in_array($method,['GET','DELETE'],true)) throw Fault::denied();
            $answer=$headers->get('X-SoHub-Answer');
            if ($answer !== null && ($web || count($headers->all('X-SoHub-Answer')) !== 1
                || !Uuid::isValid($answer) || strlen($answer)!==36 || strtolower($answer)!==$answer)) throw Fault::invalid();
            $file=$this->db->transaction(fn () => $store->get($access->current($id),$key,$method==='DELETE',$answer));
            if (!$file) return new Response('',204,self::HEADERS);
            $size=strlen($file['bytes']);
            $offset=0;
            if ($headers->has('X-SoHub-Offset')) {
                $start=$headers->get('X-SoHub-Offset');
                if ($web || count($headers->all('X-SoHub-Offset')) !== 1 || !preg_match('/^[1-9][0-9]{0,6}$/D',$start)
                    || (int)$start >= $size || $headers->all('X-SoHub-Digest')!==[$file['digest']]) throw Fault::invalid();
                $offset=(int)$start;
            }
            return new Response(substr($file['bytes'],$offset),200,self::HEADERS+['Content-Type'=>'application/octet-stream',
                'Content-Disposition'=>'attachment; filename="attachment"; filename*=UTF-8\'\''.rawurlencode($file['name']),
                'X-SoHub-Name'=>rawurlencode($file['name']), 'X-SoHub-Media'=>$file['media'],
                'X-SoHub-Digest'=>$file['digest'], 'X-SoHub-Size'=>(string)$size, 'X-SoHub-Offset'=>(string)$offset]
                + ($answer === null ? [] : ['X-SoHub-Answer'=>$answer]));
        } catch (Fault $error) {
            return new Response('', $error->status, self::HEADERS);
        }
    }
}
