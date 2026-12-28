<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

/** Fixed, local renderer. Frames and credentials never enter a command line. */
final class PaneImage
{
    public static function supported(): bool
    {
        return self::render(null) === '';
    }

    public static function snapshot(NativeTranscript $log, bool $automatic = false): ?string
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
        $png = self::render($columns."\n".$frame[0]);
        $log->verify();
        return $png && $log->editor->readable() ? $png : null;
    }

    private static function render(?string $data): ?string
    {
        $args = ['python3','-IB',dirname(__DIR__,2).'/scripts/snapshot.py'];
        if ($data===null) $args[]='--check';
        $proc=proc_open($args,[['pipe','r'],['pipe','w'],['file','/dev/null','w']],$pipes,null,
            ['PATH'=>'/usr/local/bin:/usr/bin:/bin','LANG'=>'C.UTF-8']);
        if (!is_resource($proc)) return null;
        $limit=hrtime(true)+2_000_000_000;
        $output='';
        try {
            stream_set_blocking($pipes[0],false);
            stream_set_blocking($pipes[1],false);
            $remaining=$data ?? '';
            do {
                if (is_resource($pipes[0])) {
                    if ($remaining!=='') {
                        $n=@fwrite($pipes[0],$remaining);
                        if ($n===false) return null;
                        $remaining=substr($remaining,$n);
                    }
                    if ($remaining==='') fclose($pipes[0]);
                }
                $part=fread($pipes[1],65536);
                if ($part===false || strlen($output)+strlen($part)>1048576) return null;
                $output.=$part;
                $status=proc_get_status($proc);
                if (!$status['running'] && feof($pipes[1])) return $status['exitcode']===0 ? $output : null;
                if ($part==='') usleep(2000);
            } while (hrtime(true)<$limit);
            return null;
        } finally {
            foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
            if (proc_get_status($proc)['running']) proc_terminate($proc,9);
            proc_close($proc);
        }
    }
}
