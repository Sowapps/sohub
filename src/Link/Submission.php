<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

enum Submission: string
{
    // Deferred is evidence of no input whatsoever.
    case Deferred = 'deferred';
    case Transmitted = 'transmitted';
    case Unknown = 'unknown';

    // Observation only. A partial paste may be withdrawn. A second Claude input can become
    // the only owner of the merged answer even when Enter was not acknowledged by tmux.
    public function needsObservation(bool $staged, bool $joiningClaude): bool
    {
        return $this === self::Unknown && ($staged || $joiningClaude);
    }
}
