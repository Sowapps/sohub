<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

final class LocalPeer
{
    // Query the connected descriptor. A private path alone cannot identify its receiver.
    public static function paired($peer, \Closure $receiver): bool
    {
        $process = @proc_open(['python3', '-IB', __DIR__.'/../../scripts/dev/channel-peer.py'],
            [0=>['file','/dev/null','r'], 1=>['pipe','w'], 2=>['file','/dev/null','w'], 3=>$peer], $pipes);
        if (!is_resource($process)) return false;
        $identity = trim(stream_get_contents($pipes[1]));
        fclose($pipes[1]);
        return proc_close($process) === 0 && preg_match('/^([1-9][0-9]*) ([01])$/D', $identity, $match)
            && $receiver((int)$match[1], $match[2] === '1');
    }

    /** The MCP bridge always calls the local process verifier, including during a one-shot read. */
    public static function messageReader(int $pid, bool $sameInterpreter): bool
    {
        if (!$sameInterpreter) return false;
        $args = explode("\0", (string)@file_get_contents("/proc/$pid/cmdline"));
        $dev = dirname(__DIR__, 2).'/scripts/dev';
        // Include the trailing NUL field from procfs in each command's exact argument count.
        $fields = match ($args[4] ?? '') {
            'permission' => 7,
            'form-file' => 8,
            'message', 'photo', 'captures', 'reception', 'document' => 9,
            default => 0,
        };
        if (count($args) !== $fields
            || array_slice($args, 1, 3) !== ['-IB', $dev.'/agent.py', '--mcp']) return false;
        $stat = (string)@file_get_contents("/proc/$pid/stat");
        if (!preg_match('/^\d+ \(.*\) [RSD] (\d+) /D', $stat, $match)) return false;
        $command = explode("\0", (string)@file_get_contents('/proc/'.$match[1].'/cmdline'));
        return count($command) === 4 && $command[1] === '-IB' && $command[2] === $dev.'/sohub-mcp.py';
    }
}
