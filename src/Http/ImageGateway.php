<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Http;

/** Optional delivery through a private web server location after ticket verification. */
interface ImageGateway
{
    public function internalUri(string $id): string;
}
