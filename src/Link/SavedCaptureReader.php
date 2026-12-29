<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

/** One step of an on-demand read. The caller waits between steps, never the delivery loop. */
interface SavedCaptureReader
{
    /** @return array{status:string,items?:array,data?:string} */
    public function savedCapture(string $request, ?string $image): array;
}
