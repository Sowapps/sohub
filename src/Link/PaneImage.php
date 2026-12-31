<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

/** Fixed, local renderer. Frames and credentials never enter a command line. */
final class PaneImage
{
    // Concurrent cold starts can exceed two seconds. Only the local diagnostic
    // has no viewer or ticket deadline. It still gets one bounded render.
    private const int DIAGNOSTIC_MS = 5000;

    /** Read only after a ticket. The uploader must verify the live pane again after rendering. */
    public static function grid(NativeTranscript $log, bool $automatic): ?string
    {
        $log->verify();
        if (!$log->editor->readable()) return null;
        $frame = $log->editor->liveFrame($columns);
        if (!$frame || !$columns) return null;
        if ($automatic) {
            $client = $log->editor->client;
            $running = $client === AgentClient::Codex && $log->running(time()+1) !== null;
            if (Activity::classify($client, $frame[0], $frame[1], $frame[2], $running,
                    !$running && $log->idle()) !== 'unknown') return null;
        }
        return $columns."\n".$frame[0];
    }

    /** Synchronous diagnostic only. The live relay drives PaneRender without waiting. */
    public static function snapshot(NativeTranscript $log, bool $automatic = false): ?string
    {
        $input = self::grid($log,$automatic);
        if ($input === null) return null;
        $job = new PaneRender($input,self::DIAGNOSTIC_MS);
        while (($png=$job->poll()) === null) usleep(2000);
        $log->verify();
        return $log->editor->readable() ? $png : null;
    }
}
