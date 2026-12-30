<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

use Symfony\Component\Uid\Uuid;

/** One occurrence, one human decision, at most one attempt. The fingerprint never leaves the host. */
final class PermissionRelay
{
    private ?array $visible = null;
    private ?string $prompt = null;

    private ?PermissionTrace $trace = null;

    public function __construct(private readonly PermissionChannel $channel, private readonly PermissionTarget $target,
        private readonly ?\Closure $record = null) {}

    /** Match only the wording observed independently in the current activity sample. */
    public function offered(AgentClient $client, string $dialog): ?string
    {
        if ($this->prompt === null || !$this->visible) return null;
        $menu = ['text'=>$this->visible['text'], 'choices'=>$this->visible['choices']];
        return Activity::dialog($client, $menu) === $dialog ? $this->prompt : null;
    }

    /** A decision takes precedence over dispatch on the same page. */
    public function beforeDelivery(): bool
    {
        try {
            $screen = $this->target->observe();
        } catch (PermissionReadPending) {
            // No renewal, claim or key on an unreadable frame. Only a fresh
            // matching observation can poll again within the server's lease.
            $this->trace?->note(PermissionEvent::ObservationLost);
            return false;
        } catch (\Throwable) {
            $this->trace?->note(PermissionEvent::ObservationLost);
            $screen = null;
        }
        if ($screen === null) {
            if ($this->visible !== null) $this->withdraw();
            return false;
        }
        try {
            if ($this->prompt === null || $this->visible !== $screen) {
                $this->trace?->note($this->visible === $screen ? PermissionEvent::SameObservation : PermissionEvent::Replaced);
                $this->prompt = (string) Uuid::v4();
                $this->trace = new PermissionTrace($this->prompt, $this->record);
                $this->trace->note(PermissionEvent::Offered);
                $this->visible = $screen;
            }
            $until = hrtime(true) + 2_500_000_000;
            $decision = $this->channel->pollPermission([
                'id'=>$this->prompt, 'text'=>$screen['text'], 'choices'=>$screen['choices'],
            ]);
        } catch (LinkOutdated) {
            $this->trace?->note(PermissionEvent::Expired);
            $this->trace = null;
            // The hub retired the offer before a claim. Only a fresh occurrence can now be answered.
            $this->visible = $this->prompt = null;
            return false;
        } catch (\Throwable) {
            // A lost claim response grants no input. Leave unrelated delivery available.
            $this->trace?->note(PermissionEvent::PollLost);
            // The server might already have consumed the claim. Use a new offer after re-observation.
            $this->prompt = null;
            return false;
        }
        if ($decision === null) return false;
        if (count($decision) !== 3 || ($decision['prompt'] ?? null) !== $this->prompt
            || !is_string($ticket = $decision['ticket'] ?? null) || strlen($ticket) !== 36
            || strtolower($ticket) !== $ticket || !Uuid::isValid($ticket)
            || !is_int($choice = $decision['choice'] ?? null) || $choice < 1 || $choice > 9
            || !in_array($choice, array_column($screen['choices'], 'id'), true)) {
            $this->trace->note(PermissionEvent::InvalidDecision);
            return false;
        }

        // Retire this occurrence before the effect, even on a lost receipt or an unchanged screen.
        $this->prompt = null;
        $this->trace->claim($choice, $ticket);
        try {
            $state = hrtime(true) < $until ? $this->target->answer($screen['fingerprint'], $choice, $until, $this->trace) : 'failed';
        } catch (\Throwable) {
            $state = 'unknown';
        }
        $menu = PermissionMenu::tryFrom($state);
        if ($menu) {
            $this->trace->note($menu->event());
        } elseif ($state !== 'answered') {
            $this->trace->note($state === 'failed' ? PermissionEvent::NotSent : PermissionEvent::Unconfirmed);
        }
        try {
            $this->channel->reportPermission($ticket, $menu || in_array($state, ['answered','failed'], true) ? $state : 'unknown');
            $this->trace->note(PermissionEvent::Reported);
        } catch (\Throwable) {
            $this->trace->note(PermissionEvent::ReportLost);
            // A missing receipt is uncertain at the hub. Never retry a decision.
        }
        return true;
    }

    /** Forget the local offer before I/O, even if the withdrawal response is lost. */
    private function withdraw(): void
    {
        $trace = $this->trace;
        $this->visible = $this->prompt = $this->trace = null;
        $trace?->note(PermissionEvent::Withdrawn);
        try {
            $empty = $this->channel->pollPermission(null) === null;
            $trace?->note($empty ? PermissionEvent::WithdrawalAcknowledged : PermissionEvent::WithdrawalLost);
        } catch (LinkOutdated) {
            $trace?->note(PermissionEvent::Expired);
        } catch (\Throwable) {
            $trace?->note(PermissionEvent::WithdrawalLost);
        }
    }
}
