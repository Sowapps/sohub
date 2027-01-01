<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

use stdClass;

// All calls take place in the same transaction as the caller and audit checks.
interface ProjectStore
{
    public function page(Context $caller, ?string $cursor): array;
    public function lockTrial(Context $caller, string $project, string $trial): int;
    public function receipt(Context $caller, stdClass $write): ?array;
    public function switchTrial(Context $caller, stdClass $write): array;
    public function confirm(Context $caller, array $result): void;
}
