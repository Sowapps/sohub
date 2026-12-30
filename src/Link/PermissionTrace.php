<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

use Closure;

/**
 * One opaque occurrence on one adapter. Only the adapter can report its actual key.
 * A receipt from tmux does not indicate whether the application saved a rule.
 */
final class PermissionTrace
{
    private ?int $choice = null;
    private ?string $ticket = null;
    private readonly int $start;
    private ?PermissionEvent $last = null;

    public function __construct(private readonly string $occurrence, private readonly ?Closure $record)
    {
        $this->start = hrtime(true);
    }

    public function claim(int $choice, string $ticket): void
    {
        $this->choice = $choice;
        $this->ticket = hash('sha256', $ticket);
        $this->note(PermissionEvent::Claimed);
    }

    public function note(PermissionEvent $event, ?int $digit = null): void
    {
        if (!$this->record || ($this->last === $event &&
            in_array($event, [PermissionEvent::PollLost, PermissionEvent::SameObservation, PermissionEvent::ObservationLost], true))) return;
        $this->last = $event;
        try {
            ($this->record)($this->occurrence, $event, $this->ticket, $this->choice, $digit,
                intdiv(hrtime(true) - $this->start, 1_000_000));
        } catch (\Throwable) {
            // Diagnostics may fail independently. Never throw past a possibly delivered key.
            error_log('Permission audit unavailable. Inspect private ledger storage.');
        }
    }
}
