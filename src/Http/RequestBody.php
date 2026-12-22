<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Http;

use Sowapps\SoHub\Protocol\Fault;
use Sowapps\SoHub\Protocol\Json;
use Symfony\Component\HttpFoundation\Request;

final class RequestBody
{
    /** Bound the read even when the transport does not provide Content-Length. */
    public static function read(Request $request): string
    {
        $length = $request->headers->get('Content-Length');
        if ($length !== null) {
            if (!ctype_digit($length)) {
                throw Fault::invalid();
            }
            if ((int) $length > Json::MAX_BYTES) {
                throw new Fault('too_large', 413, 'Request body too large.');
            }
        }
        $stream = $request->getContent(true);
        if (!is_resource($stream) || ($body = stream_get_contents($stream, Json::MAX_BYTES + 1)) === false) {
            throw Fault::invalid();
        }
        if (strlen($body) > Json::MAX_BYTES) {
            throw new Fault('too_large', 413, 'Request body too large.');
        }
        if ($length !== null && (int) $length !== strlen($body)) {
            throw Fault::invalid();
        }
        return $body;
    }
}
