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

    public function __construct(private readonly PermissionChannel $channel, private readonly PermissionTarget $target) {}

    /** A decision takes precedence over dispatch on the same page. */
    public function beforeDelivery(): bool
    {
        try {
            $screen = $this->target->observe();
        } catch (\Throwable) {
            $screen = null;
        }
        try {
            if ($screen === null) {
                if ($this->visible !== null) {
                    $this->visible = $this->prompt = null;
                    $this->channel->pollPermission(null);
                }
                return false;
            }
            if ($this->visible !== $screen) {
                $this->prompt = (string) Uuid::v4();
                $this->visible = $screen;
            }
            if ($this->prompt === null) return false;
            $until = hrtime(true) + 2_500_000_000;
            $decision = $this->channel->pollPermission([
                'id'=>$this->prompt, 'text'=>$screen['text'], 'choices'=>$screen['choices'],
            ]);
        } catch (LinkOutdated) {
            // The hub retired the offer before a claim. Only a fresh occurrence can now be answered.
            $this->visible = $this->prompt = null;
            return false;
        } catch (\Throwable) {
            // A lost claim response grants no input. Leave unrelated delivery available.
            return false;
        }
        if ($decision === null || count($decision) !== 3 || ($decision['prompt'] ?? null) !== $this->prompt
            || !is_string($ticket = $decision['ticket'] ?? null) || strlen($ticket) !== 36
            || strtolower($ticket) !== $ticket || !Uuid::isValid($ticket)
            || !is_int($choice = $decision['choice'] ?? null) || $choice < 1 || $choice > 9
            || !in_array($choice, array_column($screen['choices'], 'id'), true)) return false;

        // Retire this occurrence before the effect, even on a lost receipt or an unchanged screen.
        $this->prompt = null;
        try {
            $state = hrtime(true) < $until ? $this->target->answer($screen['fingerprint'], $choice, $until) : 'failed';
        } catch (\Throwable) {
            $state = 'unknown';
        }
        try {
            $this->channel->reportPermission($ticket, in_array($state, ['answered','failed'], true) ? $state : 'unknown');
        } catch (\Throwable) {
            // A missing receipt is uncertain at the hub. Never retry a decision.
        }
        return true;
    }
}
