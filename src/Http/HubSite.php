<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Http;

use Sowapps\SoHub\Identity\Browser;
use Sowapps\SoHub\Protocol\Fault;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class HubSite
{
    public function __construct(private Web $web, private Browser $browser) {}

    public function handle(Request $request): Response
    {
        try {
            $path = $request->getPathInfo();
            if ($request->getRealMethod() === 'GET' && $path === '/callback') {
                $result = $this->browser->finish($request);
            } elseif ($path === '/computer' && $request->getRealMethod() === 'POST') {
                $ctx = $this->browser->authenticate($request, 'web');
                if (!$ctx || $request->headers->get('Origin') !== $this->browser->origin
                    || $ctx !== $request->request->get('view')) {
                    throw Fault::denied();
                }
                $this->browser->computer($ctx, $request->request->get('name', ''));
                $result = new RedirectResponse('/app/', 303);
            } elseif ($path === '/app/' && $request->getRealMethod() === 'GET'
                && !$request->headers->has('X-SoHub-View') && !$this->browser->authenticate($request, 'web')) {
                // A sign-in that ended elsewhere leaves its cookie here: forget the last list before asking again.
                if ($request->cookies->has(Browser::COOKIE) && $request->headers->get('Sec-Fetch-Mode') === 'navigate') {
                    $result = Web::forget('/app/');
                    $result->headers->setCookie(Browser::cookie(Browser::COOKIE, '')->withExpires(1));
                } else {
                    $result = $this->browser->start();
                }
            } else {
                return $this->web->handle($request);
            }
            $result->headers->add(['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
            return $result;
        } catch (Fault $error) {
            return new Response('', $error->status);
        }
    }
}
