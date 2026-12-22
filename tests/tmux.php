<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Link\GuardedPrompt;
use Sowapps\SoHub\Link\TmuxPane;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__).'/vendor/autoload.php';

$directory = sys_get_temp_dir().'/sohub-'.bin2hex(random_bytes(12));
if (!mkdir($directory, 0700)) {
    throw new RuntimeException('Cannot initialize a private terminal test.');
}
$socket = $directory.'/socket';
$tmux = static function (string ...$arguments) use ($socket, $directory): string {
    $child = proc_open(['tmux', '-S', $socket, '-f', '/dev/null', ...$arguments], [
        0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
    ], $pipes, $directory);
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($child) !== 0) {
        throw new RuntimeException('Test server rejected '.($arguments[0] ?? '').' '.$error);
    }
    return trim($output);
};
$check = static function (bool $ok, string $message) {
    if (!$ok) {
        throw new RuntimeException($message);
    }
};
$start = static fn () => $tmux('new-session', '-d', '-P', '-F', '#{pane_id}', '-s', 'sample', 'exec cat');
$running = false;
try {
    $target = $start();
    $running = true;
    $neighbor = $tmux('new-window', '-P', '-F', '#{pane_id}', '-n', 'selected', 'exec cat');
    usleep(100000);
    $bound = TmuxPane::pin($socket, $target);
    $check($bound !== null && !$bound instanceof GuardedPrompt, 'Observation cannot authorize a write');
    $check(TmuxPane::pin($socket, 'sample') === null, 'A name is not a pane identity');
    $check(TmuxPane::pin($socket, '%999999') === null, 'Missing target');
    $check($target !== $neighbor, 'Different panes');
    // Only the two cat processes created above ever receive test text.
    $tmux('send-keys', '-t', $target, '-l', '--', 'Local draft 42');
    usleep(100000);
    $check(str_contains($bound->snapshot() ?? '', 'Local draft 42'), 'Observe the pinned pane');
    $check(trim($tmux('capture-pane', '-p', '-t', $neighbor)) === '', 'Leave selected neighbor untouched');
    $tmux('set-window-option', '-t', $target, 'synchronize-panes', 'on');
    $check($bound->snapshot() === null, 'Synchronized input must not be used');
    $tmux('set-window-option', '-t', $target, 'synchronize-panes', 'off');
    $tmux('copy-mode', '-t', $target);
    $check($bound->snapshot() === null, 'Copy mode is not a prompt');
    $tmux('kill-server');
    $running = false;
    usleep(150000);
    $check($bound->snapshot() === null, 'Stopped server');
    $replacement = $start();
    $running = true;
    $check($replacement === $target && $bound->snapshot() === null, 'Reused coordinates are not continuity');
    echo "Isolated tmux checks passed.\n";
} finally {
    if ($running) {
        $tmux('kill-server');
    }
    if (file_exists($socket)) {
        unlink($socket);
    }
    rmdir($directory);
}
