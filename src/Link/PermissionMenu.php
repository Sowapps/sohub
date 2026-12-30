<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;


/** A live menu after input always needs another explicit decision. */
enum PermissionMenu: string
{
    case Different = 'different';
    case Identical = 'identical';
    case Successor = 'successor';

    public function event(): PermissionEvent
    {
        return match ($this) {
            self::Different => PermissionEvent::DifferentMenu,
            self::Identical => PermissionEvent::IdenticalMenu,
            self::Successor => PermissionEvent::SuccessorMenu,
        };
    }
}
