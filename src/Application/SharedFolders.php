<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

interface SharedFolders
{
    /** Recheck live authority. A replacement grant has a different identity.
     * @return array{id:string,profile_id:string,host_id:string,definition:string,profile_revision:int}
     */
    public function binding(string $context, string $contact): array;
}
