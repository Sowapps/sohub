<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Http;

use Sowapps\SoHub\Application\{WorkstationPrints, WorkstationRequests};
use Sowapps\SoHub\Protocol\Fault;
use Symfony\Component\HttpFoundation\{JsonResponse, Request, Response};

final readonly class WorkstationIntake
{
    public const string PATH = '/api/v1/workstation/request';

    public function __construct(private WorkstationRequests $requests, private bool $enabled) {}

    public function handle(Request $request): Response
    {
        $headers = ['Cache-Control'=>'no-store'];
        if (!$this->enabled || $request->getSchemeAndHttpHost() !== 'https://sohub.forge.sowapps.com'
            || $request->getPathInfo() !== self::PATH) {
            return new Response('', 404, $headers);
        }
        // The gateway consumes Basic. Neither a header nor a receipt identifies a workstation.
        foreach (['authorization', 'x-sohub-authorization', 'origin', 'cookie', 'x-http-method-override'] as $name) {
            if ($request->headers->has($name)) return new Response('', 400, $headers);
        }
        if ($request->getRealMethod() !== 'POST' || $request->query->count()
            || $request->headers->all('content-type') !== ['application/json']) {
            return new Response('', 400, $headers);
        }
        try {
            $body = stream_get_contents($request->getContent(true), 256);
            $data = json_decode($body, true, 3, JSON_THROW_ON_ERROR);
            if (!is_array($data)) throw Fault::invalid();
            $prints = new WorkstationPrints($data);
            // Exact compact encoding rejects duplicate fields and trailing data.
            if ($prints->canonical() !== $body) throw Fault::invalid();
            $receipt = $this->requests->stage($prints);
            return $receipt === null ? new Response('', 429, $headers)
                : new JsonResponse(['receipt'=>$receipt], 202, $headers);
        } catch (\JsonException) {
            return new Response('', 400, $headers);
        } catch (Fault $fault) {
            return new Response('', $fault->status, $headers);
        }
    }
}
