<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

use stdClass;

interface Link
{
    public function poll(Context $host, stdClass $filter): array;

    public function dispatch(Context $host, stdClass $write): Outcome;

    public function acknowledge(Context $host, stdClass $write): Outcome;
}
