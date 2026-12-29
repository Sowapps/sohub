<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

function blocked(string $reason): never
{
    fwrite(STDERR, "Blocked. $reason\n");
    exit(2);
}

function privateDirectory(string $dir): void
{
    if (realpath($dir) !== $dir || !is_dir($dir) || fileowner($dir) !== posix_geteuid() || (fileperms($dir) & 0777) !== 0700) {
        blocked('Use an absolute, owned 0700 directory for private state and sockets.');
    }
}

// Keep the same directory lock as workstation.py for the lifetime of a Claude
// link. A prepared direct channel cannot hand off its contact to this adapter.
function reserveClaudeRoute(string $home, bool $starting): mixed
{
    if ($home === '' || realpath($home) !== $home || !is_dir($home)) {
        blocked('Use the same absolute Linux home as the Claude client.');
    }
    $root = $home;
    foreach (['.local', 'state', 'sohub', 'claude'] as $name) {
        $root .= '/'.$name;
        if (!file_exists($root) && !is_link($root)) {
            if (!$starting) return null;
            if (!@mkdir($root, 0700) && !is_dir($root)) blocked('Cannot reserve the Claude delivery route.');
        }
        if (!is_dir($root) || is_link($root) || !is_executable($root)) blocked('Cannot verify the Claude delivery route.');
    }
    privateDirectory($root);
    $lock = @fopen($root, 'r');
    if (!$lock || !flock($lock, LOCK_SH | LOCK_NB)
        || file_exists($root.'/keys.json') || is_link($root.'/keys.json')
        || file_exists($root.'/receipts.json') || is_link($root.'/receipts.json')) {
        blocked('Claude workstation channel present or busy. Contact transfer is unavailable. Keep the original route.');
    }
    return $lock;
}

// Only the qualified thread key from NativeTranscript and the input mode
// survive a restart. No path, transcript content or credential is persisted.
function remoteBinding(string $directory, string $threadKey, bool $channel, string $action): mixed
{
    $path = $directory.'/terminal.binding';
    $expected = ($channel ? 'claude-channel ' : 'tmux ').$threadKey."\n";
    if (!file_exists($path) && !is_link($path)) {
        if ($action === 'check') {
            fwrite(STDERR, "No saved thread. Use bind for an offline selection before starting.\n");
            return null;
        }
        if ($action === 'verify') blocked('No saved thread. Use bind first.');
        $mask = umask(0077);
        $handle = @fopen($path, 'x+b');
        umask($mask);
        if (!$handle || !flock($handle, LOCK_EX | LOCK_NB)
            || fwrite($handle, $expected) !== strlen($expected) || !fsync($handle)) {
            blocked('Cannot save a new thread binding. Inspect the private state before retrying.');
        }
        return $handle;
    }
    if (realpath($path) !== $path || !is_file($path) || fileowner($path) !== posix_geteuid()
        || (fileperms($path) & 0777) !== 0600 || stat($path)['nlink'] !== 1) {
        blocked('Use an owned 0600 terminal.binding file without links.');
    }
    $handle = @fopen($path, 'rb');
    if (!$handle || !flock($handle, LOCK_EX | LOCK_NB)) blocked('The saved thread is busy or unavailable.');
    if (fread($handle, 128) !== $expected) {
        blocked('Saved thread or delivery mode differs. Restore the original selection.');
    }
    return $handle;
}
