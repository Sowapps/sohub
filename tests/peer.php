<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Link\{HttpsDeliveryTransport, LocalPublisher, SessionReply, TmuxPane, TmuxSession};

require dirname(__DIR__).'/vendor/autoload.php';

// One disposable peer per process. Only the editor is simulated. The contact, private
// socket, session credential and MCP calls follow the same path as the terminal link.
if (PHP_SAPI !== 'cli' || $argc !== 6 || !ctype_digit($argv[1]) || stream_isatty(STDIN)) {
    exit(2);
}
[, $port, $socket, $target, $ledger, $name] = $argv;
$host = new HttpsDeliveryTransport('https://127.0.0.1:'.$port, trim(fgets(STDIN, 256)));
$pane = TmuxPane::pin($socket, $target) ?? throw new RuntimeException('Missing peer pane.');
$session = TmuxSession::register($host, $pane, $name, gmdate('Y-m-d\TH:i:s\Z', time() + 180),
    static function (string $credential) use (&$reply, $port): void {
        $reply = new SessionReply('https://localhost:'.$port, $credential);
    }, sharing: true, outbound: true) ?? throw new RuntimeException('Peer registration failed.');
try {
    $publisher = new LocalPublisher($ledger, $session, $reply);
    echo $session->contact, "\n";
    // EOF on the control pipe ends this session even if its parent exits unexpectedly.
    $write = $except = null;
    while ($session->active()) {
        $read = [STDIN];
        if (stream_select($read, $write, $except, 0, 20000) !== 0) {
            break;
        }
        $publisher->tick();
    }
} finally {
    $session->end();
}
