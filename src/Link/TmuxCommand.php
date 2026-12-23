<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

/** @internal Only fixed local commands. Never use a remote argument vector. */
final class TmuxCommand
{
    public static function run(string $socket, array $arguments, ?string $input = null): ?string
    {
        $process = proc_open(['tmux', '-S', $socket, ...$arguments], [
            0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w'],
        ], $pipes);
        if (!is_resource($process)) {
            return null;
        }
        $end = hrtime(true) + 500_000_000;
        $output = '';
        stream_set_blocking($pipes[1], false);
        try {
            if ($input !== null && (strlen($input) > 4096 || @fwrite($pipes[0], $input) !== strlen($input))) {
                return null;
            }
            fclose($pipes[0]);
            do {
                $part = fread($pipes[1], 8192);
                if ($part === false || strlen($output) + strlen($part) > 65536) {
                    return null;
                }
                $output .= $part;
                $status = proc_get_status($process);
                if (!$status['running'] && feof($pipes[1])) {
                    return $status['exitcode'] === 0 ? $output : null;
                }
                if ($part === '') {
                    usleep(2000);
                }
            } while (hrtime(true) < $end);
            return null;
        } finally {
            if (is_resource($pipes[0])) {
                fclose($pipes[0]);
            }
            fclose($pipes[1]);
            if (proc_get_status($process)['running']) {
                proc_terminate($process, 9);
            }
            proc_close($process);
        }
    }
}
