<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Link\{AgentClient, HttpsDeliveryTransport, LinkUnavailable, LocalDelivery, MachineLink, NativeTranscript,
    SessionReply, TmuxPane, TmuxPrompt, TmuxSession};

require dirname(__DIR__).'/vendor/autoload.php';

if (PHP_SAPI !== 'cli' || $argc !== 9 || stream_isatty(STDIN)) {
    fwrite(STDERR, "Usage: php scripts/link.php CLIENT BINARY SOCKET %PANE LOG LEDGER NAME UNTIL < HOST_SECRET\n");
    exit(2);
}
$session = null;
$status = 0;
try {
    [, $client, $binary, $socket, $target, $file, $ledger, $name, $until] = $argv;
    $pane = TmuxPane::pin($socket, $target) ?? throw new RuntimeException();
    $editor = $pane->editor(AgentClient::from($client), $binary, getenv('SOHUB_CODEX_BASH_CHILD') === '1');
    $log = new NativeTranscript($editor, $file);
    $forge = getenv('SOHUB_FORGE_LOOPBACK') === '1';
    $host = new HttpsDeliveryTransport(getenv('SOHUB_ORIGIN'), trim((string) fgets(STDIN, 256)), $forge);
    fclose(STDIN);
    $stop = false;
    if (function_exists('pcntl_async_signals')) {
        pcntl_async_signals(true);
        foreach ([SIGINT, SIGTERM] as $signal) {
            pcntl_signal($signal, static function () use (&$stop) { $stop = true; });
        }
    }
    $session = TmuxSession::register($host, $pane, $name, $until, static function ($secret) use (&$reply, $forge) {
        $reply = new SessionReply(getenv('SOHUB_MCP_ORIGIN'), $secret, $forge);
    }) ?? throw new RuntimeException();
    $prompt = new TmuxPrompt($session, $log);
    $driver = new LocalDelivery($ledger, $session->contact, $session->instance, $prompt);
    $link = new MachineLink($host, [$session->contact => $driver]);
    $cursor = null;
    echo "Session registered.\n";
    while (!$stop && $session->observe()) {
        $log->verify();
        $cursor = $link->poll($cursor);
        for ($try = 1; ; ++$try) {
            try {
                if ($prompt->relay($reply)) {
                    echo "Reply confirmed.\n";
                }
                break;
            } catch (LinkUnavailable $error) {
                if ($try >= 2 || !$session->observe()) {
                    throw $error;
                }
                usleep(300000);
            }
        }
        usleep(1000000);
    }
} catch (Throwable) {
    fwrite(STDERR, "Link stopped. Check local binding, access and uncertain deliveries before restarting.\n");
    $status = 1;
} finally {
    try {
        $session?->end();
    } catch (Throwable) {
        fwrite(STDERR, "Retirement unconfirmed. Verify or revoke this session on the host.\n");
        $status = 1;
    }
}
exit($status);
