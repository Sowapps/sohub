<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Link\{AgentClient, HttpsEndpoint, NativeTranscript, TmuxPane};

require __DIR__.'/binding.php';

function wslArguments(string $action, string $directory): array
{
    privateDirectory($directory);
    $file = $directory.'/target.json';
    if (realpath($file) !== $file || !is_file($file) || fileowner($file) !== posix_geteuid()
        || (fileperms($file) & 0777) !== 0600 || stat($file)['nlink'] !== 1 || filesize($file) > 16384) {
        blocked('Use an owned 0600 target.json file without links.');
    }
    $target = json_decode((string)@file_get_contents($file), true);
    $fields = ['client', 'binary', 'socket', 'pane', 'log', 'name', 'until'];
    if (!is_array($target) || count($target) !== count($fields)) blocked('Check the target.json fields.');
    foreach ($fields as $field) {
        if (!is_string($target[$field] ?? null) || $target[$field] === '' || str_contains($target[$field], "\0")) {
            blocked("Check the target.json field $field.");
        }
    }
    putenv('SOHUB_FORGE_AUTH_FILE='.$directory.'/forge-auth');
    return [__FILE__, $action, 'forge', $target['client'], $target['binary'], $target['socket'],
        $target['pane'], $target['log'], $directory.'/delivery', $target['name'], $target['until']];
}

function inspectPane(array $args, bool $bashChild): NativeTranscript
{
    [$client, $binary, $socket, $target, $file, $ledger, $name, $until] = $args;
    if (!AgentClient::tryFrom($client)) blocked('Choose codex, codex-bash or claude.');
    if (trim($name) === '' || !mb_check_encoding($name, 'UTF-8') || mb_strlen($name) > 100 || preg_match('/[[:cntrl:]]/u', $name)) {
        blocked('Use a display name of 1 to 100 characters without control characters.');
    }
    $deadline = strtotime($until);
    if (!$deadline || $deadline <= time() || gmdate('Y-m-d\TH:i:s\Z', $deadline) !== $until) {
        blocked('Supply a future UTC expiry in YYYY-MM-DDTHH:MM:SSZ format.');
    }
    privateDirectory(dirname($socket));
    if (getenv('SOHUB_CLAUDE_CHANNEL') === '1'
        && ($client !== 'claude' || getenv('SOHUB_SESSION_OUTBOUND') !== '1')) {
        blocked('Only a standalone Claude session with an explicit publisher can receive channel events.');
    }
    if (getenv('SOHUB_SESSION_OUTBOUND') === '1') {
        if (getenv('SOHUB_SESSION_SHARING') !== '1') blocked('Outbound publication requires explicit session sharing.');
        if (strlen($ledger) + 42 >= 108) blocked('Use a shorter ledger path for the publisher socket.');
    }
    if (realpath($socket) !== $socket || @fileowner($socket) !== posix_geteuid()
        || !($pane = TmuxPane::pin($socket, $target))) {
        blocked('Check tmux, the private socket, exact pane ID, copy mode and synchronized input.');
    }
    try {
        $editor = $pane->editor(AgentClient::from($client), $binary, $bashChild);
    } catch (Throwable) {
        blocked('Check the foreground agent, selected client mode, executable and competing links.');
    }
    try {
        return new NativeTranscript($editor, $file);
    } catch (Throwable) {
        blocked('Select the existing absolute JSONL transcript owned by this process.');
    }
}

if (PHP_SAPI !== 'cli') exit(2);
if (PHP_SAPI === 'cli' && $argc === 2 && $argv[1] === '--version') {
    require dirname(__DIR__,2).'/vendor/autoload.php';
    echo \Sowapps\SoHub\Http\Web::RELEASE."\n";
    exit;
}
$capabilities = $argc === 2 && $argv[1] === 'capabilities';
$doctor = $argc === 3 && $argv[1] === 'doctor';
$wsl = $argc === 3 && in_array($argv[1], ['wsl-bind', 'wsl-verify', 'wsl-check', 'wsl-start'], true);
if (!$capabilities && !$doctor && !$wsl && ($argc !== 11 || !in_array($argv[1], ['check', 'start'], true)
    || !in_array($argv[2], ['https', 'forge'], true))) {
    blocked('Usage: php scripts/remote/link.php doctor LEDGER | check|start https|forge CLIENT BINARY SOCKET %PANE LOG LEDGER NAME UNTIL');
}
$missing = [];
if (PHP_OS_FAMILY !== 'Linux' || !is_readable('/proc/self/stat')) $missing[] = 'Linux with /proc';
if (PHP_VERSION_ID < 80500) $missing[] = 'PHP CLI 8.5';
if (!function_exists('posix_geteuid') || posix_geteuid() === 0) $missing[] = 'non-root POSIX account';
if (!ini_get('allow_url_fopen')) $missing[] = 'URL streams';
foreach (['pcntl_async_signals', 'proc_open'] as $function) {
    if (!function_exists($function)) $missing[] = $function;
}
foreach (['openssl','pdo_pgsql','sodium','ctype'] as $extension) {
    if (!extension_loaded($extension)) $missing[] = $extension;
}
if ($missing) blocked('Missing requirements: '.implode(', ', $missing).'.');
if ($capabilities) {
    echo "PHP CLI requirements verified. Run doctor after installing dependencies.\n";
    exit;
}
if ($wsl) $argv = wslArguments(substr($argv[1], 4), $argv[2]);
$ledger = $argv[$doctor ? 2 : 8];
privateDirectory($ledger);
if (!is_writable($ledger)) blocked('The private ledger must be writable.');
$autoload = dirname(__DIR__, 2).'/vendor/autoload.php';
if (!is_readable($autoload)) blocked('Install the locked Composer dependencies first.');
require $autoload;
if ($doctor) {
    $tmux = @proc_open(['tmux', '-V'], [0=>['file','/dev/null','r'], 1=>['file','/dev/null','w'],
        2=>['file','/dev/null','w']], $pipes);
    if (!$tmux || proc_close($tmux) !== 0) blocked('Install tmux on the Linux path.');
    if (!class_exists(Symfony\Component\Uid\Uuid::class)) blocked('Check the locked Composer dependencies.');
    echo "Local runtime, tmux and private ledger verified. No connection attempted.\n";
    exit(0);
}
$start = $argv[1] === 'start';
$bashChild = $argv[3] === 'codex-bash';
if ($bashChild) $argv[3] = 'codex';
if ($argv[3] === 'claude') {
    $claudeRouteLock = reserveClaudeRoute((string)getenv('HOME'), $start);
}
$local = $wsl && in_array($argv[1], ['bind', 'verify'], true);
$forge = $argv[2] === 'forge';
$hub = $forge ? HttpsEndpoint::FORGE_HUB : (string) getenv('SOHUB_ORIGIN');
$mcp = $forge ? HttpsEndpoint::FORGE_MCP : (string) getenv('SOHUB_MCP_ORIGIN');
if ($forge && !getenv('SOHUB_FORGE_AUTH_FILE')) blocked('Set SOHUB_FORGE_AUTH_FILE for Forge.');
if (!$forge && (getenv('SOHUB_FORGE_AUTH_FILE') !== false || HttpsEndpoint::isForge($hub) || HttpsEndpoint::isForge($mcp))) {
    blocked('Use forge mode with the approved private Forge authorization file.');
}
if (!$local) try {
    $api = new HttpsEndpoint($hub, 'probe');
    $reply = new HttpsEndpoint($mcp, 'probe');
    if (strtolower($hub) === strtolower($mcp)) throw new InvalidArgumentException();
} catch (InvalidArgumentException) {
    blocked($forge ? 'Check the private Forge authorization file, permissions and format.'
        : 'Set distinct trusted SOHUB_ORIGIN and SOHUB_MCP_ORIGIN HTTPS origins without a path.');
}
if ($start) {
    $source = fstat(STDIN);
    if (!$source || ($source['mode'] & 0170077) !== 0100000 || $source['uid'] !== posix_geteuid()
        || $source['nlink'] !== 1 || !preg_match('/^sh_[0-9a-f]{64}\r?\n?$/D', (string) fread(STDIN, 70)) || !rewind(STDIN)) {
        blocked('Redirect a private, owned host credential file on standard input.');
    }
}
$selectedTranscript = inspectPane(array_slice($argv, 3), $bashChild);
if ($wsl) {
    $channel = getenv('SOHUB_CLAUDE_CHANNEL') === '1';
    $threadLock = remoteBinding(dirname($ledger), $selectedTranscript->threadKey(), $channel, $argv[1]);
    if ($local) {
        echo $argv[3].' thread verified. '.($channel ? 'Claude channel only.' : 'tmux input only.')
            ." No connection attempted. Phone delivery unverified.\n";
        exit;
    }
}
if (!$api->probe(false)) blocked('Hub challenge missing. Check TLS, routing, gateway credentials and redirects.');
if (!$reply->probe(true)) blocked('MCP challenge missing. Check TLS, routing, gateway credentials and redirects.');
unset($api, $reply);
try {
    $selectedTranscript->verify();
    if (!$selectedTranscript->editor->current()) throw new RuntimeException();
} catch (Throwable) {
    blocked('The selected process, pane or transcript changed during the checks.');
}
if (!$start) {
    echo "Pane, transcript and HTTPS challenges verified. SoHub authorization untested. No registration attempted.\n";
    exit(0);
}

// Only these host opt-ins carry over. Never inherit a supervisor or its credential channels.
$options = ['SOHUB_CLAUDE_CHANNEL', 'SOHUB_SESSION_STEERING', 'SOHUB_SESSION_SHARING', 'SOHUB_SESSION_OUTBOUND', 'SOHUB_SESSION_ACTIVITY'];
foreach (array_keys(getenv()) as $key) {
    if ($forge && $key === 'SOHUB_FORGE_AUTH_FILE') continue;
    if (in_array($key, $options, true) && getenv($key) === '1') continue;
    if (str_starts_with($key, 'SOHUB_')) putenv($key);
}
putenv("SOHUB_ORIGIN=$hub");
if ($bashChild) putenv('SOHUB_CODEX_BASH_CHILD=1');
putenv("SOHUB_MCP_ORIGIN=$mcp");
$argv = [dirname(__DIR__).'/link.php', ...array_slice($argv, 3)];
$argc = count($argv);
putenv('SOHUB_REMOTE_PUBLISHER=1');
// Allow a sleeping workstation time to recover its route. Never restart registration.
$retryDelays = [300000, 750000, 1500000, 3000000, ...array_fill(0, 5, 5000000), ...array_fill(0, 17, 15000000)];
$connectionChanged = static function (bool $online): void {
    static $previous = true;
    if ($online === $previous) return;
    $previous = $online;
    fwrite(STDERR, $online ? "Connection restored. Same session.\n"
        : "Connection interrupted. Retrying the same session.\n");
};
require $argv[0];
