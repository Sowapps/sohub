<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

interface CancelChannel
{
    /** Consume at most one instruction from the current successful poll.
     * @return array{action:'cancel'|'resume'|'compact'|'auto',ticket:?string,until:int}|null Only automatic checks omit a ticket.
     */
    public function takeCancel(): ?array;

    public function confirmAutomatic(string $delivery): bool;

    public function reportCancel(string $ticket, string $state): void;
}
