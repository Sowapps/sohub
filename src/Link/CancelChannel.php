<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

interface CancelChannel
{
    /** Consume at most one instruction from the current successful poll.
     * @return array{action:string,until:int}|null Manual ticket or 'auto', with a monotonic deadline.
     */
    public function takeCancel(): ?array;

    public function confirmAutomatic(string $delivery): bool;

    public function reportCancel(string $ticket, string $state): void;
}
