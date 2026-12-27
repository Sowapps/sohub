<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

/** A private pipe can only advance the next normal poll. Loss is harmless. */
final class DiscoverySignal
{
    private int $after = 0;
    private bool $pending = false;

    public function __construct(private mixed $stream)
    {
        if (!is_resource($stream) || !stream_set_blocking($stream, false)) $this->stream = null;
    }

    public function ready(): bool
    {
        if (!$this->stream) return false;
        // Bound each read and coalesce bursts. A sustained stream must leave room
        // for the original idle work and can never submit anything directly.
        $bytes = @fread($this->stream, 8192);
        if ($bytes === false || ($bytes === '' && feof($this->stream))) {
            $this->stream = null;
            return false;
        }
        if ($bytes !== '' && trim($bytes, '!') === '') $this->pending = true;
        $now = hrtime(true);
        if (!$this->pending || $now < $this->after) return false;
        $this->after = $now + 1_000_000_000;
        $this->pending = false;
        return true;
    }
}
