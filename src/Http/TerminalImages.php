<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Http;

use Sowapps\SoHub\Infrastructure\{CurrentAccess,Database,TerminalImage};
use Sowapps\SoHub\Protocol\Fault;
use Symfony\Component\HttpFoundation\{JsonResponse,Request,Response};
use Symfony\Component\Uid\Uuid;

/** Authenticated image transfer only. Neither endpoint accepts terminal text or commands. */
final readonly class TerminalImages
{
    private const array HEADERS = [
        'Cache-Control'=>'private, no-store', 'Referrer-Policy'=>'no-referrer',
        'X-Content-Type-Options'=>'nosniff', 'Content-Security-Policy'=>"default-src 'none'; sandbox",
    ];

    public function __construct(private Database $db, private IdentityProvider $identity, private string $channel) {}

    public function handle(Request $request): Response
    {
        try {
            $web = $this->channel === 'web';
            $id = $this->identity->authenticate($request,$this->channel);
            $method = $request->getRealMethod();
            if (!$id || ($web && ($request->headers->get('X-SoHub-View') !== $id
                || ($method !== 'GET' && $request->headers->get('Origin') !== $request->getSchemeAndHttpHost())))) {
                throw Fault::denied();
            }
            $access = new CurrentAccess($this->db);
            // Repeat viewers share the browser's budget with its connectors.
            // A rejected refresh rolls back its charge before creating a ticket.
            $live = $web && $request->headers->get('X-SoHub-Live')==='1';
            $idle = $this->db->transaction(fn () => $live
                ? $access->admitLive($id, $method==='POST')
                : $access->admit($id));
            $headers = self::HEADERS;
            if ($live) $headers['SoHub-Idle-Seconds'] = (string) $idle;
            $key = substr($request->getPathInfo(),strlen($web ? '/app/terminal-image/' : '/api/v1/terminal-image/'));
            if ($request->query->count() || strlen($key)!==36 || !Uuid::isValid($key)) throw Fault::invalid();
            $images = new TerminalImage($this->db);
            if ($web) {
                if (RequestBody::read($request)!=='') throw Fault::invalid();
                if ($method==='POST') {
                    $hint = $request->headers->get('X-SoHub-Capture-Episode');
                    if ($hint!==null && !Uuid::isValid($hint)) throw Fault::invalid();
                    $period = $request->headers->get('X-SoHub-Capture-Period');
                    if ($period !== null && (!preg_match('/^[1-9]\d?$/D',$period)
                        || count($request->headers->all('X-SoHub-Capture-Period')) !== 1)) throw Fault::invalid();
                    $ticket=$this->db->transaction(fn () => $images->request($access->current($id),$key,$hint,$live,
                        $period === null ? null : (int)$period));
                    return new JsonResponse(['ticket'=>$ticket],202,$headers);
                }
                if ($method!=='GET') throw Fault::denied();
                $png=$this->db->transaction(fn () => $images->take($access->current($id),$key));
                if (!$png) return new Response('',202,$headers+['Retry-After'=>(string) $idle]);
                return new Response($png,200,$headers+['Content-Type'=>'image/png',
                    'Content-Disposition'=>'attachment; filename="terminal.png"']);
            }
            if ($method!=='POST' || $request->headers->get('Content-Type')!=='image/png') throw Fault::invalid();
            $stream=$request->getContent(true);
            $png=is_resource($stream) ? stream_get_contents($stream,1048577) : false;
            if (!$png || strlen($png)>1048576) throw Fault::invalid();
            $this->db->transaction(fn () => $images->upload($access->current($id),$key,$png));
            return new JsonResponse(['ok'=>true],200,self::HEADERS);
        } catch (Fault $error) {
            $headers=self::HEADERS;
            if ($error->retryAfter) $headers['Retry-After']=(string)$error->retryAfter;
            return new Response('',$error->status,$headers);
        }
    }
}
