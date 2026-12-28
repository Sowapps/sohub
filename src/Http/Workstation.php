<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Http;

use Sowapps\SoHub\Application\{ImageStorage, WorkstationLeases};
use Sowapps\SoHub\Protocol\Fault;
use Symfony\Component\HttpFoundation\{JsonResponse, Request, Response};

final readonly class Workstation
{
    public function __construct(private WorkstationLeases $leases, private ?ImageStorage $images = null) {}

    public function handle(Request $request, ?string $fingerprint): Response
    {
        $headers = ['Cache-Control'=>'no-store'];
        $features = $request->headers->all('x-sohub-channel');
        if ($request->getRealMethod() !== 'POST' || $request->getMethod() !== 'POST'
            || ($features && $features !== ['paired-author, images'])
            || $request->query->count() || $request->getContent() !== '' || $request->headers->has('origin')) {
            return new Response('', 400, $headers);
        }
        try {
            if (!$fingerprint) throw Fault::denied();
            $images = $features && $this->images?->enabled();
            $lease = $this->leases->refresh($fingerprint, $images);
            // Older clients expect the original four fields and cannot handle pictures.
            if ($features) $lease['features'] = $images ? ['paired-author', 'images'] : ['paired-author'];
            return new JsonResponse($lease,200,$headers);
        } catch (Fault $error) {
            return new Response('', $error->status===503 ? 503 : 403, $headers);
        }
    }
}
