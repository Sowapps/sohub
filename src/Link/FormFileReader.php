<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

/** Optional capability of the bound session. Callers never choose a host or path. */
interface FormFileReader
{
    /** @return array{name:string,media:string,digest:string,bytes:string} */
    public function formFile(string $id): array;
}
