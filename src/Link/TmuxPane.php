<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

// Host side only. A matching snapshot is a local observation, never a
// GuardedPrompt. This class deliberately has no terminal input operation.
final readonly class TmuxPane
{
    private const string FORMAT = '#{pid}|#{session_id}|#{pane_id}|#{pane_pid}|#{pane_dead}|#{pane_in_mode}|#{synchronize-panes}|#{pane_current_command}';

    private function __construct(
        private string $socket,
        private string $pane,
        private string $binding,
    ) {}

    // The local host supplies both coordinates. Never bind to a name or to
    // whichever pane happens to be selected when a delivery arrives.
    public static function pin(string $socket, string $pane): ?self
    {
        if (!str_starts_with($socket, '/') || !preg_match('/^%[0-9]+$/D', $pane)) {
            return null;
        }
        $binding = self::identity($socket, $pane);
        return $binding === null ? null : new self($socket, $pane, $binding);
    }

    /** Return bounded text for the local client adapter. Never forward it to the hub. */
    public function snapshot(): ?string
    {
        if ($this->binding !== self::identity($this->socket, $this->pane)) {
            return null;
        }
        $screen = self::read($this->socket, ['capture-pane', '-p', '-t', $this->pane, '-S', '-0']);
        if ($screen === null || !mb_check_encoding($screen, 'UTF-8')
            || $this->binding !== self::identity($this->socket, $this->pane)) {
            return null;
        }
        return $screen;
    }

    private static function identity(string $socket, string $pane): ?string
    {
        clearstatcache(true, $socket);
        $stat = @lstat($socket);
        if (!$stat || ($stat['mode'] & 0170000) !== 0140000) {
            return null;
        }
        $raw = self::read($socket, ['display-message', '-p', '-t', $pane, self::FORMAT]);
        if ($raw === null) {
            return null;
        }
        $identity = rtrim($raw, "\n");
        if (!preg_match('/^[0-9]+\|\$[0-9]+\|(%[0-9]+)\|[0-9]+\|0\|0\|0\|[^|\r\n]+$/D', $identity, $match)
            || $match[1] !== $pane) {
            return null;
        }
        return $stat['dev'].'/'.$stat['ino'].'/'.$identity;
    }

    private static function read(string $socket, array $arguments): ?string
    {
        $process = proc_open(['tmux', '-S', $socket, ...$arguments], [
            0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w'],
        ], $pipes);
        if (!is_resource($process)) {
            return null;
        }
        $end = hrtime(true) + 500_000_000;
        $output = '';
        stream_set_blocking($pipes[1], false);
        try {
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
            fclose($pipes[1]);
            if (proc_get_status($process)['running']) {
                proc_terminate($process, 9);
            }
            proc_close($process);
        }
    }
}
