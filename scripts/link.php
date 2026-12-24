<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Link\{AgentClient, HttpsDeliveryTransport, LinkThrottled, LinkUnavailable, LocalDelivery, MachineLink, NativeTranscript,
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
    $pin = null;
    if ($forge && getenv('SOHUB_DRIVER_HANDOVER') === '1') {
        $pin = json_decode(fgets(STDIN, 8192), true, 8, JSON_THROW_ON_ERROR);
        if (isset($pin['completed_thread'])) {
            if (!hash_equals($log->threadKey(), $pin['completed_thread'])) {
                throw new RuntimeException();
            }
        } else {
            $recovered = $log->recover($pin);
        }
    }
    $credential = $pin['host'] ?? fgets(STDIN, 256);
    if ($forge && !$pin && $credential === false && feof(STDIN)) {
        // Reserved for the local supervisor. No credential consumed and no registration attempted.
        exit(75);
    }
    $host = new HttpsDeliveryTransport(getenv('SOHUB_ORIGIN'), trim((string) $credential), $forge);
    unset($credential);
    fclose(STDIN);
    $stop = false;
    if (function_exists('pcntl_async_signals')) {
        pcntl_async_signals(true);
        foreach ([SIGINT, SIGTERM] as $signal) {
            pcntl_signal($signal, static function () use (&$stop) { $stop = true; });
        }
    }
    // Approval may arrive while the owner is reading scrollback. Keep the
    // original process and transcript pinned, without registering a paused pane.
    $deadline = strtotime($until);
    if (!$editor->current()) {
        fwrite(STDERR, "Waiting for the original pane to resume.\n");
    }
    while (!$editor->current() && !$stop && time() < $deadline) {
        $log->verify();
        usleep(250000);
    }
    $log->verify();
    if ($stop || time() >= $deadline) {
        throw new RuntimeException();
    }
    $sharing = getenv('SOHUB_SESSION_SHARING') === '1';
    $steering = $client === 'codex' && getenv('SOHUB_SESSION_STEERING') === '1';
    $images = getenv('SOHUB_SESSION_IMAGES') === '1';
    $outbound = $sharing && getenv('SOHUB_SESSION_OUTBOUND') === '1';
    $accept = static function ($secret, $recipient) use (&$reply, $forge) {
        $reply = new SessionReply(getenv('SOHUB_MCP_ORIGIN'), $secret, $forge, $recipient);
    };
    if ($pin !== null) {
        $session = TmuxSession::resume($host, $pane, $pin, $until);
        $accept($pin['session'], $session->recipient);
        unset($pin);
    } else {
        $session = TmuxSession::register($host, $pane, $name, $until, $accept, $sharing, $outbound, $images, $steering, $log->threadKey())
            ?? throw new RuntimeException();
    }
    $feed = $sharing ? $log->feed($host, $session) : null;
    $unavailable = false;
    $prompt = new TmuxPrompt($session, $log, $images ? $host : null, $steering, $recovered ?? null);
    $driver = new LocalDelivery($ledger, $session->contact, $session->instance, $prompt);
    $publisher = $outbound && $session->recipient
        ? new Sowapps\SoHub\Link\LocalPublisher($ledger, $session, $reply) : null;
    $link = new MachineLink($host, [$session->contact => $driver]);
    // Only discovery and an identical, unconfirmed reply can use this policy.
    $retry = static function (int $attempt) use (&$stop, $session, $log): bool {
        $delays = [300000, 750000, 1500000, 3000000, ...array_fill(0, 17, 5000000)];
        if ($stop || !isset($delays[$attempt - 1])) {
            return false;
        }
        usleep($delays[$attempt - 1]);
        if ($stop || !$session->observe()) {
            return false;
        }
        $log->verify();
        return true;
    };
    $activity = getenv('SOHUB_SESSION_ACTIVITY') === '1';
    $previous = $lastDialog = $incident = $sentIncident = null;
    $again = $pollAt = 0;
    $cursor = null;
    echo "Session registered.\n";
    while (!$stop && $session->observe()) {
        $log->verify();
        if ($activity) {
            $state = \Sowapps\SoHub\Link\Activity::sample($log,$dialog);
            if ($dialog !== $lastDialog) {
                $incident = $dialog ? (string)\Symfony\Component\Uid\Uuid::v7() : null;
                $lastDialog = $dialog;
            }
            if ($state !== $previous || $incident !== $sentIncident || time() >= $again) {
                try {
                    $session->report($client,$state,getenv('SOHUB_SESSION_SERVER') ?: null,getenv('SOHUB_SESSION_PROJECT') ?: null,$incident);
                    $previous = $state;
                    $sentIncident = $incident;
                    $again = time()+($host->idleSeconds() === 1 ? 5 : 7);
                } catch (LinkThrottled $refusal) {
                    sleep($refusal->seconds);
                    continue;
                } catch (Throwable) {
                    // A missed sample expires independently of the delivery channel.
                    if ($previous === null) fwrite(STDERR,"Activity reporting unavailable.\n");
                }
            }
        }
        $publisher?->tick();
        try {
            $advanced = false;
            if (hrtime(true) >= $pollAt) {
                $cursor = $link->poll($cursor, $retry, $advanced);
                $pollAt = $advanced || $cursor ? 0 : hrtime(true) + $host->idleSeconds() * 1_000_000_000;
            }
        } catch (LinkThrottled $refusal) {
            // Recheck identity, eligibility and deadline on a fresh poll.
            $cursor = null;
            sleep($refusal->seconds);
            continue;
        }
        for ($try = 1; ; ++$try) {
            try {
                if ($prompt->relay($reply)) {
                    echo "Reply confirmed.\n";
                }
                break;
            } catch (LinkThrottled $refusal) {
                sleep($refusal->seconds);
                continue 2;
            } catch (LinkUnavailable $error) {
                if (!$retry($try)) {
                    throw $error;
                }
            }
        }
        if ($feed && !$stop && $session->active()) {
            try {
                $feed->tick($host->idleSeconds());
                $unavailable = false;
            } catch (Throwable) {
                // Publication failures must not stop ordinary correlated replies.
                if (!$unavailable) {
                    fwrite(STDERR, "Session synchronization delayed.\n");
                }
                $unavailable = true;
            }
        }
        // Drain a burst promptly. A deferral or an empty poll restores the normal cadence.
        usleep($advanced || $cursor ? 50000 : 500000);
    }
} catch (Throwable) {
    fwrite(STDERR, "Link stopped. Check local binding, access and uncertain deliveries before restarting.\n");
    $status = 1;
} finally {
    try {
        unset($publisher);
        $session?->end();
    } catch (Throwable) {
        fwrite(STDERR, "Retirement unconfirmed. Verify or revoke this session on the host.\n");
        $status = 1;
    }
}
exit($status);
