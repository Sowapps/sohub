<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

/** Recheck access after the delivery attempt has ended. */
interface OriginalImageTransport extends ImageTransport
{
    /** @return array{string,string} Validated extension and image bytes. */
    public function originalImage(string $image, string $attempt, string $message): array;
}
