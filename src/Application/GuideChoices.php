<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

interface GuideChoices
{
    /** Lock both active device grants and return the source match and per-module choices. */
    public function open(Context $caller, string $device): array;

    /** Atomically compare the previous revision, including zero for an untouched module. */
    public function save(string $device, string $module, int $previous, string $decision, int $version, ?int $active): void;
}
