<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

use Sowapps\SoHub\Protocol\{Fault, Operation};

// The selected groups expand to concrete, versioned grants once, at consent.
// Later additions to a group must never extend an existing grant.
final class AssistantRights
{
    private const array PERSONAL = [Operation::Send, Operation::History, Operation::Message, Operation::Inbox, Operation::Receive];
    private const array PEER = [Operation::Peers, Operation::PeerSend];

    public static function select(Context $owner, bool $peer): array
    {
        $requested = $peer ? [...self::PERSONAL, ...self::PEER] : self::PERSONAL;
        if (self::effective($owner, $requested, $peer) !== $requested) throw Fault::denied();
        return $requested;
    }

    public static function effective(Context $owner, array $granted, bool $peer): array
    {
        if (!$owner->canChooseTiming()) return [];
        return array_values(array_filter($granted, static fn ($op) =>
            (in_array($op, self::PERSONAL, true) && in_array($op, $owner->operations, true))
            || ($peer && in_array($op, self::PEER, true))));
    }

    public static function supports(Operation $op): bool
    {
        return in_array($op, self::PERSONAL, true) || in_array($op, self::PEER, true);
    }
}
