<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

/** Bound to the current host link. A poll can consume one explicit human decision. */
interface PermissionChannel
{
    /**
     * @param array{id:string,text:string,choices:list<array{id:int,label:string}>}|null $prompt
     * @return array{ticket:string,prompt:string,choice:int}|null
     */
    public function pollPermission(?array $prompt): ?array;

    /** Menu observations carry no proof of acceptance and are sent with state unknown. */
    public function reportPermission(string $ticket, string $state): void;
}
