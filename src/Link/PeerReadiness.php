<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

/** A private notice may only start a separate turn, never join an existing one. */
interface PeerReadiness
{
    public function readyForPeer(): bool;
}
