<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

/** Handle the current poll before considering any message for dispatch. Never retain input for a retry. */
final class Cancellation
{
    private bool $awaitingEditor = false;

    public function __construct(private readonly CancelChannel $channel, private readonly CancelTarget $target,
        private readonly string $contact, private readonly string $instance) {}

    /** A true result leaves the entire poll page untouched. */
    public function beforeDelivery(array $items): bool
    {
        $request = $this->channel->takeCancel();
        if (!$request) return false;
        $manual = $request['action'] !== 'auto';
        $state = 'failed';
        $attempted = false;
        try {
            $widget = null;
            if (!$manual) {
                if ($this->awaitingEditor) {
                    if ($this->target->emptyEditor()) $this->awaitingEditor = false;
                    return false;
                }
                $waiting = array_find($items, fn ($item) => $item['contact_point_id'] === $this->contact
                    && $item['instance'] === $this->instance && strtotime($item['expires_at']) > time());
                if (!$waiting) return false;
                $widget = $this->target->widget();
                if ($widget === null) return false;
                if (!$this->channel->confirmAutomatic($waiting['id'])) return false;
            }
            if (hrtime(true) < $request['until']) {
                $this->awaitingEditor = true;
                $attempted = true;
                $state = $this->target->cancel($widget, $request['until']);
            }
        } catch (\Throwable) {
            if (!$manual && !$attempted) return false;
            $state = 'unknown';
        }
        if ($manual) {
            try {
                $this->channel->reportCancel($request['action'], $state);
            } catch (\Throwable) {
                // The server exposes uncertainty after a lost receipt. Never send another press.
            }
        }
        return true;
    }
}
