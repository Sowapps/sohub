<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Http;

use Sowapps\SoHub\Application\{Registry, SavedCaptures as Captures};
use Sowapps\SoHub\Protocol\{Fault, Json};
use Symfony\Component\HttpFoundation\{JsonResponse, Request, Response};
use Symfony\Component\Uid\Uuid;

final readonly class SavedCaptures
{
    private const array HEADERS = [
        'Cache-Control'=>'private, no-store', 'Referrer-Policy'=>'no-referrer',
        'X-Content-Type-Options'=>'nosniff', 'Content-Security-Policy'=>"default-src 'none'; sandbox",
    ];

    public function __construct(private Registry $registry, private IdentityProvider $identity,
        private string $channel, private Captures $captures) {}

    private static function uuid(mixed $value): string
    {
        if (!is_string($value) || strlen($value)!==36 || strtolower($value)!==$value || !Uuid::isValid($value)) {
            throw Fault::invalid();
        }
        return $value;
    }

    private static function json(Request $request): array
    {
        if ($request->headers->get('Content-Type')!=='application/json') throw Fault::invalid();
        return (array) Json::object(RequestBody::read($request));
    }

    private static function answer(Request $request): array
    {
        if ($request->headers->get('Content-Type')==='image/png') {
            $stream = $request->getContent(true);
            $png = is_resource($stream) ? stream_get_contents($stream,1048577) : false;
            if (!$png || strlen($png)>1048576) throw Fault::invalid();
            $info = @getimagesizefromstring($png);
            if (!$info || $info[2]!==IMAGETYPE_PNG || !$info[0] || !$info[1] || $info[0]>4096 || $info[1]>3072
                || !str_ends_with($png,"IEND\xaeB\x60\x82")) throw Fault::invalid();
            return [null,$png];
        }
        $body = self::json($request);
        if ($body===['denied'=>true]) return [null,null];
        if (array_keys($body)!==['items'] || !is_array($body['items']) || count($body['items'])>50) {
            throw Fault::invalid();
        }
        $items = [];
        foreach ($body['items'] as $item) {
            if (!$item instanceof \stdClass || count((array)$item)!==2 || !is_int($item->at ?? null)
                || $item->at<0 || $item->at>8640000000000000) throw Fault::invalid();
            $id = self::uuid($item->id ?? null);
            if (isset($items[$id])) throw Fault::invalid();
            $items[$id] = ['id'=>$id,'at'=>$item->at];
        }
        return [array_values($items),null];
    }

    public function handle(Request $request): Response
    {
        try {
            $web = $this->channel==='web';
            $method = $request->getRealMethod();
            $id = $this->identity->authenticate($request,$this->channel);
            if (!$id || ($web && ($request->headers->get('X-SoHub-View')!==$id
                || ($method!=='GET' && $request->headers->get('Origin')!==$request->getSchemeAndHttpHost())))) {
                throw Fault::denied();
            }
            $this->registry->admit($id);
            if (!in_array($method,['GET','POST'],true) || $request->server->get('QUERY_STRING','')!==''
                || ($method==='GET' && RequestBody::read($request)!=='')) throw Fault::invalid();
            $path = $request->getPathInfo();
            $base = $web ? '/app/saved-captures' : '/api/v1/saved-captures';
            if ($web && $method==='GET' && $path===$base) {
                return new JsonResponse(['items'=>$this->captures->pending($id)],200,self::HEADERS);
            }
            if ($web && $method==='POST' && $path===$base) {
                $contact = self::uuid($request->headers->get('X-SoHub-Contact'));
                if (self::json($request)!==['withdraw'=>true]) throw Fault::invalid();
                $this->captures->withdraw($id,$contact);
                return new JsonResponse(['ok'=>true],200,self::HEADERS);
            }
            if (!str_starts_with($path,$base.'/')) throw Fault::invalid();
            $key = self::uuid(substr($path,strlen($base)+1));
            if ($web) {
                if ($method!=='POST') throw Fault::invalid();
                $contact = self::uuid($request->headers->get('X-SoHub-Contact'));
                $this->captures->answer($id,$contact,$key,...self::answer($request));
                return new JsonResponse(['ok'=>true],200,self::HEADERS);
            }
            if ($method==='GET') {
                return new Response($this->captures->take($id,$key),200,self::HEADERS+[
                    'Content-Type'=>'application/octet-stream','Content-Disposition'=>'attachment; filename="terminal.png"']);
            }
            $body = self::json($request);
            if ($body && array_keys($body)!==['image_id']) throw Fault::invalid();
            $image = $body ? self::uuid($body['image_id']) : null;
            $result = $this->captures->request($id,$key,$image);
            if ($result===null) return new JsonResponse(['status'=>'pending'],202,self::HEADERS+['Retry-After'=>'1']);
            return new JsonResponse(['status'=>'ready']+($image===null ? ['items'=>$result] : []),200,self::HEADERS);
        } catch (Fault $error) {
            $headers = self::HEADERS;
            if ($error->retryAfter) $headers['Retry-After'] = (string)$error->retryAfter;
            return new Response('', $error->status, $headers);
        }
    }
}
