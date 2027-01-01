<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

interface DocumentReader
{
    /** Return verified bytes only for the exact received attachment of this caller. */
    public function document(Context $caller, string $message, string $file): array;
}
