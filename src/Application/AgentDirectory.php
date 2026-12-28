<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

// Only host-declared entries. The browser never supplies a folder, owner, agent code or command.
interface AgentDirectory
{
    /** @return array{fresh:bool,expires_in:int,items:list<array{id:string,server:string,project:string,label:string,state:string,contact?:string}>} */
    public function snapshot(Context $viewer): array;

    /** Request a start against a current stopped observation. Duplicate requests have one effect. */
    public function request(Context $viewer, string $observation): void;
}
