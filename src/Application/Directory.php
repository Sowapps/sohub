<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

use Sowapps\SoHub\Protocol\Operation;
use stdClass;

interface Directory
{
    public function page(Context $caller, Operation $operation, stdClass $filter, bool $web = false): array;
}
