<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Http;

use Sowapps\SoHub\Application\{Registry, SharedText as Viewer};
use Sowapps\SoHub\Protocol\{Fault, Json};
use Symfony\Component\HttpFoundation\{JsonResponse, Request, Response};
use Symfony\Component\Uid\Uuid;

/** Keep message IDs and relative paths out of URLs, history and referrers. */
final readonly class SharedText
{
    private const array HEADERS = [
        'Cache-Control'=>'private, no-store', 'Referrer-Policy'=>'no-referrer',
        'X-Content-Type-Options'=>'nosniff', 'Content-Security-Policy'=>"default-src 'none'; sandbox",
    ];

    public function __construct(private Registry $registry, private IdentityProvider $identity, private Viewer $viewer) {}

    public function handle(Request $request): Response
    {
        try {
            $context = $this->identity->authenticate($request,'web');
            if (!$context || $request->headers->get('X-SoHub-View')!==$context
                || $request->headers->get('Origin')!==$request->getSchemeAndHttpHost()) throw Fault::denied();
            $this->registry->admit($context);
            if ($request->getRealMethod()!=='POST' || $request->getPathInfo()!=='/app/shared-text'
                || $request->server->get('QUERY_STRING','')!=='' || $request->headers->get('Content-Type')!=='application/json') {
                throw Fault::invalid();
            }
            $input = Json::object(RequestBody::read($request));
            if (count((array)$input)!==3 || !is_string($input->contact ?? null) || !Uuid::isValid($input->contact)
                || !is_string($input->message ?? null) || !Uuid::isValid($input->message)
                || !is_string($input->link ?? null)) throw Fault::invalid();
            $text = $this->viewer->open($context,$input->contact,$input->message,$input->link);
            return new JsonResponse(['text'=>$text],200,self::HEADERS);
        } catch (Fault $error) {
            return new Response('', $error->status, self::HEADERS);
        }
    }
}
