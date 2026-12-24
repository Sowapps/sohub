<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

interface ImageTransport
{
    /** @return array{string,string} Validated extension and image bytes. */
    public function image(string $id, string $attempt): array;
}
