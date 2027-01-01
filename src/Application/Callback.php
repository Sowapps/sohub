<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

interface Callback
{
    /** Return the status and bounded body. Zero means no conclusive response. */
    public function post(#[\SensitiveParameter] string $url, #[\SensitiveParameter] array $headers, string $body): array;
}
