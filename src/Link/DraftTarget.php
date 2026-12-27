<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

/** Only a locally observed draft can be cleared. The network supplies no text or keys. */
interface DraftTarget
{
    /** @return array{state:string,text?:string} */
    public function handleDraft(string $ticket, ?string $preview, int $until): array;
}
