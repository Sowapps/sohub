<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

interface LiveSubscriptions
{
    /** Grant access only to the caller's own source. A null result keeps the browser polling. */
    public function grant(Context $caller): ?array;
}
