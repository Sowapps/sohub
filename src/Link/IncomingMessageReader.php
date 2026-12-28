<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

/** Only the active native turn can supply an incoming message. */
interface IncomingMessageReader
{
    /** @param callable(array,int):bool $deliver True after the paired reader confirmed the entire page. */
    public function readMessage(string $contact, string $message, array $process, int $page, callable $deliver): bool;
}
