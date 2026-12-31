<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

/** Unlike a task file, a chat document always belongs to one delivered message. */
interface DocumentReader
{
    /** @return array{name:string,media:string,digest:string,bytes:string} */
    public function document(string $id, string $message): array;
}
