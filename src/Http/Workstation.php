<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Http;

use Sowapps\SoHub\Application\WorkstationLeases;
use Sowapps\SoHub\Protocol\Fault;
use Symfony\Component\HttpFoundation\{JsonResponse, Request, Response};

final readonly class Workstation
{
    public function __construct(private WorkstationLeases $leases) {}

    public function handle(Request $request, ?string $fingerprint): Response
    {
        $headers = ['Cache-Control'=>'no-store'];
        if ($request->getRealMethod() !== 'POST' || $request->getMethod() !== 'POST'
            || $request->query->count() || $request->getContent() !== '' || $request->headers->has('origin')) {
            return new Response('', 400, $headers);
        }
        try {
            if (!$fingerprint) throw Fault::denied();
            return new JsonResponse($this->leases->refresh($fingerprint),200,$headers);
        } catch (Fault $error) {
            return new Response('', $error->status===503 ? 503 : 403, $headers);
        }
    }
}
