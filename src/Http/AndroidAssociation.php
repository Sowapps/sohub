<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Http;

use Symfony\Component\HttpFoundation\{JsonResponse, Request, Response};

/** Public, even before database recovery. Never include request or session data. */
final readonly class AndroidAssociation
{
    public const string PATH = '/.well-known/assetlinks.json';

    public function __construct(private string $certificate) {}

    public function handle(Request $request): Response
    {
        if (explode('?', $request->getRequestUri(), 2)[0] !== self::PATH) {
            return new Response('', 404);
        }
        $method = $request->getRealMethod();
        if (!in_array($method, ['GET', 'HEAD'], true)) {
            return new Response('', 405, ['Allow' => 'GET, HEAD']);
        }
        $hex = str_replace(':', '', $this->certificate);
        if (!preg_match('/^[0-9a-f]{64}$/iD', $hex)) {
            return new Response('', 404);
        }
        $fingerprint = implode(':', str_split(strtoupper($hex), 2));
        $response = new JsonResponse([[
            'relation' => ['delegate_permission/common.handle_all_urls', 'delegate_permission/common.use_as_origin'],
            'target' => ['namespace' => 'android_app', 'package_name' => 'com.sowapps.sohub',
                'sha256_cert_fingerprints' => [$fingerprint]],
        ]], 200, ['Cache-Control' => 'public, max-age=3600', 'X-Content-Type-Options' => 'nosniff']);
        if ($method === 'HEAD') {
            $response->setContent('');
        }
        return $response;
    }
}
