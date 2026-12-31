<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

/** @internal Read the whole pinned identity again only if evidence was unavailable. */
final class BindingProbe
{
    /**
     * @param callable(): ?bool $sample Pure observation. False is a hard refusal, null a missing observation.
     * Never pass a command that can send a key, change a lease or acknowledge a message.
     */
    public static function confirm(callable $sample): ?bool
    {
        $result = $sample();
        if ($result !== null) return $result;
        foreach ([25000, 75000] as $delay) {
            usleep($delay);
            $result = $sample();
            if ($result !== null) break;
        }
        $event = match ($result) {
            true => 'recovered',
            false => 'changed',
            null => 'unavailable',
        };
        fwrite(STDERR, "Local binding probe $event.\n");
        return $result;
    }
}
