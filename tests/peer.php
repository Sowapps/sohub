<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Link\{HttpsDeliveryTransport, LinkThrottled, LinkUnavailable, LocalPublisher, SessionReply, TmuxPane, TmuxSession};

// One disposable peer per process. Only the editor is simulated. The contact, private
// socket, session credential and MCP calls follow the same path as the terminal link.
if (PHP_SAPI !== 'cli' || $argc !== 6 || !ctype_digit($argv[1]) || stream_isatty(STDIN)) {
    exit(2);
}
[, $port, $socket, $target, $ledger, $name] = $argv;
// Only fixed exit codes cross the diagnostic boundary. Never echo an
// exception, transport response, argument, credential or local path.
$stage = 10;
try {
    require dirname(__DIR__).'/vendor/autoload.php';
    $host = new HttpsDeliveryTransport('https://127.0.0.1:'.$port, trim(fgets(STDIN, 256)));
    $stage = 20;
    $pane = TmuxPane::pin($socket, $target) ?? throw new RuntimeException();
    $stage = 30;
    $session = TmuxSession::register($host, $pane, $name, gmdate('Y-m-d\TH:i:s\Z', time() + 180),
        static function (string $credential) use (&$reply, $port, &$stage): void {
            $stage = 40;
            $reply = new SessionReply('https://localhost:'.$port, $credential);
        }, sharing: true, outbound: true);
    if (!$session) exit(31);
    try {
        $stage = 50;
        $publisher = new LocalPublisher($ledger, $session, $reply);
        echo $session->contact, "\n";
        fflush(STDOUT);
        $stage = 60;
        // EOF on the control pipe ends this session even if its parent exits unexpectedly.
        $write = $except = null;
        while ($session->active()) {
            $read = [STDIN];
            if (stream_select($read, $write, $except, 0, 20000) !== 0) break;
            $publisher->tick();
        }
    } finally {
        try {
            $session->end();
        } catch (Throwable) {
            exit(70);
        }
    }
} catch (Throwable $failure) {
    if ($stage === 30 && $failure instanceof LinkThrottled) exit(32);
    if ($stage === 30 && $failure instanceof LinkUnavailable) exit(33);
    exit($stage);
}
