<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Http;

use Symfony\Component\HttpFoundation\Request;

interface IdentityProvider
{
    // Resolve a server-owned access context only after authenticating the
    // request and checking the audience. Never accept a raw context ID.
    public function authenticate(Request $request, string $audience): ?string;
}
