<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

interface Transaction
{
    public function transaction(callable $work): mixed;

    /** Repeat a whole operation that lost a lock race and was rolled back, within a short time. */
    public function patient(callable $work, int $attempts = 5, float $seconds = 10): mixed;
}
