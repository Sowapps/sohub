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
}
