<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

/** A paired reader can request an original delivery independently of the current native turn. */
interface IncomingMessageReader
{
    public function pairedReader(array $process): bool;

    /** @return array{id:string,image_id:string,path:string,digest:string}|null Local verified transport only. */
    public function photo(string $contact, string $message, array $process, string $image): ?array;

    /** @param callable(array,int):bool $deliver True after the paired reader confirmed the entire page. */
    public function readMessage(string $contact, string $message, array $process, int $page, callable $deliver): bool;
}
