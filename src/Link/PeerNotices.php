<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

/** Low-priority hints only. Reading or answering still requires the live dialogue grant. */
final class PeerNotices
{
    private int $after = 0;
    private array $seen = [];

    public function __construct(
        private readonly SessionPublisher $source,
        private readonly LocalDelivery $delivery,
        private readonly string $contact,
        private readonly string $instance,
    ) {}

    public function tick(int $now, int $idleSeconds = 0): void
    {
        if ($now < $this->after) return;
        $this->after = $now + max(5, $idleSeconds);
        try {
            // No delivery identifier here. Only a genuinely empty, idle editor qualifies.
            if (!$this->delivery->supports($this->contact, $this->instance)) return;
            $page = $this->source->peers((object) ['notices' => true], false);
            if (!$page->items) $this->after = $now + max(15, $idleSeconds);
            foreach ($page->items as $item) {
                if (!isset($item->notice_id) || ($this->seen[$item->id] ?? null) === $item->notice_id) continue;
                $request = SubmissionRequest::peerNotice($this->contact, $this->instance, $item->peer_id,
                    $item->id, $item->notice_id);
                if (!$this->delivery->supports($this->contact, $this->instance)) return;
                $outcome = $this->delivery->submit($request);
                if ($outcome === Submission::Deferred) return;
                // The ledger also suppresses uncertain outcomes across process replacements.
                if (count($this->seen) >= 100) array_shift($this->seen);
                $this->seen[$item->id] = $item->notice_id;
                $this->after = $now + max(10, $idleSeconds);
                return;
            }
        } catch (LinkThrottled $refusal) {
            $this->after = $now + max(15, $refusal->seconds);
        } catch (\Throwable) {
            // An old or unavailable peer service cannot stop the phone link.
            $this->after = $now + 60;
        }
    }
}
