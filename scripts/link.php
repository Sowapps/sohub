<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Link\{AgentClient, BindingUnavailable, HttpsDeliveryTransport, LinkThrottled, LinkUnavailable, LocalDelivery, MachineLink, NativeTranscript,
    SessionReply, TmuxPane, TmuxPrompt, HostSession};

require_once dirname(__DIR__).'/vendor/autoload.php';

if (PHP_SAPI === 'cli' && $argv === [$argv[0], '--version']) {
    echo \Sowapps\SoHub\Http\Web::RELEASE."\n";
    exit;
}

if (PHP_SAPI !== 'cli' || $argc !== 9 || stream_isatty(STDIN)) {
    fwrite(STDERR, "Usage: php scripts/link.php CLIENT BINARY SOCKET %PANE LOG LEDGER NAME UNTIL < HOST_SECRET\n");
    exit(2);
}
$session = null;
$status = 0;
$checkpoint = false;
$stop = $interrupted = false;
$fd = getenv('SOHUB_RECOVERY_FD');
$managed = is_string($fd) && ctype_digit($fd) && (int)$fd >= 3;
try {
    [, $client, $binary, $socket, $target, $file, $ledger, $name, $until] = $argv;
    // Keep an entry point's process lock and open transcript across its network probes.
    if (isset($selectedTranscript)) {
        $log = $selectedTranscript;
        $editor = $log->editor;
        $pane = $editor->target;
    } else {
        // A replacement driver may find its pane in history. Registration and writes still require a live screen.
        $pane = TmuxPane::pin($socket, $target, $managed && getenv('SOHUB_DRIVER_HANDOVER') === '1')
            ?? throw new RuntimeException();
        $editor = $pane->editor(AgentClient::from($client), $binary, getenv('SOHUB_CODEX_BASH_CHILD') === '1');
        $log = new NativeTranscript($editor, $file);
    }
    $forge = getenv('SOHUB_FORGE_LOOPBACK') === '1';
    $pin = null;
    if (($forge || $managed) && getenv('SOHUB_DRIVER_HANDOVER') === '1') {
        $pin = json_decode(fgets(STDIN, 8192), true, 8, JSON_THROW_ON_ERROR);
        if (isset($pin['resume_thread'])) {
            if (!$managed || !hash_equals($log->threadKey(), $pin['resume_thread'])) {
                throw new RuntimeException();
            }
        } elseif (isset($pin['completed_thread'])) {
            if (!hash_equals($log->threadKey(), $pin['completed_thread'])) {
                throw new RuntimeException();
            }
        } else {
            $recovered = $log->recover($pin);
            $boundary = ['offset'=>$pin['offset'],'after'=>$pin['queued_after'] ?? null];
        }
    }
    $credential = $pin['host'] ?? fgets(STDIN, 256);
    if ($forge && !$pin && $credential === false && feof(STDIN)) {
        // Reserved for the local supervisor. No credential consumed and no registration attempted.
        exit(75);
    }
    $host = new HttpsDeliveryTransport(getenv('SOHUB_ORIGIN'), trim((string) $credential), $forge);

    fclose(STDIN);
    $stop = false;
    if (function_exists('pcntl_async_signals')) {
        pcntl_async_signals(true);
        foreach ([SIGINT, SIGTERM, SIGHUP] as $signal) {
            pcntl_signal($signal, static function (int $received) use (&$stop, &$interrupted, $managed) {
                // A managed controller uses INT for an intentional retirement.
                // TERM/HUP can arrive for the whole process group on a restart.
                if (!$stop || $received === SIGINT) {
                    $interrupted = $managed && $received !== SIGINT && getenv('SOHUB_RECOVER_SIGNALS') === '1';
                }
                $stop = true;
            });
        }
    }
    // Approval may arrive while the owner is reading scrollback. Keep the
    // original process and transcript pinned, without registering a paused pane.
    // An existing link does not wait: its replies come from the transcript alone.
    $resuming = isset($pin['resume_thread']);
    $deadline = strtotime($until);
    if (!$resuming && !$editor->current()) {
        fwrite(STDERR, "Waiting for the original pane to resume.\n");
    }
    while (!$resuming && !$editor->current() && !$stop && time() < $deadline) {
        $log->verify();
        usleep(250000);
    }
    $log->verify();
    if ($stop || time() >= $deadline) {
        throw new RuntimeException();
    }
    $sharing = getenv('SOHUB_SESSION_SHARING') === '1';
    $steering = getenv('SOHUB_SESSION_STEERING') === '1';
    $images = getenv('SOHUB_SESSION_IMAGES') === '1';
    $outbound = $sharing && getenv('SOHUB_SESSION_OUTBOUND') === '1';
    $channel = getenv('SOHUB_CLAUDE_CHANNEL') === '1';
    if ($channel && ($client !== 'claude' || !$outbound || $managed || $pin !== null || $images)) {
        throw new RuntimeException('An explicit text channel needs its own paired publisher.');
    }
    $accept = static function ($secret, $recipient) use (&$reply, &$sessionKey, $forge) {
        $sessionKey = $secret;
        $reply = new SessionReply(getenv('SOHUB_MCP_ORIGIN'), $secret, $forge, $recipient, getenv('SOHUB_ORIGIN'));
    };
    if ($pin !== null) {
        $session = HostSession::resume($host, $pane, $pin, $until);
        $accept($pin['session'], $session->recipient);
        unset($pin);
    } else {
        $session = HostSession::register($host, $pane, $name, $until, $accept, $sharing, $outbound, $images, $steering, $log->threadKey())
            ?? throw new RuntimeException();
    }
    if ($sharing && getenv('SOHUB_SESSION_CAPTURE') === '1') {
        $host->enableImagesOf($session, new Sowapps\SoHub\Link\CaptureAvailability(
            static fn (string $reason, int $delay) => fwrite(STDERR,"Terminal renderer $reason retry=$delay\n")
        ));
    }
    $feed = $sharing && !$channel ? $log->feed($host, $session) : null;
    $unavailable = false;
    $queue = getenv('SOHUB_SESSION_HUB_QUEUE');
    $stopping = static function () use (&$stop): bool { return $stop; };
    $incoming = $outbound && $session->recipient && !$channel;
    $prompt = new TmuxPrompt($session, $log, $images ? $host : null, $steering, $recovered ?? null, $boundary ?? null,
        hubQueue: $steering && ($queue === '1' || ($queue === false && $forge)), stopping: $stopping, incomingMcp: $incoming,
        transferLedger: $ledger);
    // A channel has no terminal writes and no automatic final reply. Select only once per registration.
    $input = $channel ? new Sowapps\SoHub\Link\ChannelPrompt($ledger, $session->contact, $session->instance,
        static function (?int $guideAt) use ($session, $log, $steering): bool {
            if (!$session->active()) return false;
            $state = Sowapps\SoHub\Link\Activity::sample($log);
            return $state === 'idle' || ($steering && $guideAt && in_array($state, ['working','thinking'], true));
        }, $editor->ownsChannel(...), $steering) : $prompt;
    $driver = new LocalDelivery($ledger, $session->contact, $session->instance, $input);
    $journal = $sharing && !$channel
        ? new Sowapps\SoHub\Link\LocalPermissionJournal($ledger, $session->contact, $session->instance,
            $editor->client, $log->threadKey()) : null;
    $publisher = $outbound && $session->recipient
        ? new Sowapps\SoHub\Link\LocalPublisher($ledger, $session, $reply, $incoming ? $prompt : null,
            Sowapps\SoHub\Link\LocalPeer::messageReader(...), $journal ? $journal->latest(...) : null) : null;
    $automatic = $publisher?->automatic($reply) ?? $reply;
    // An experimental channel with steering cannot prove the audience of a joined turn.
    $notices = $publisher && !($channel && $steering) ? new Sowapps\SoHub\Link\PeerNotices(
        $reply, $driver, $session->contact, $session->instance) : null;
    if ($channel && !$publisher) throw new RuntimeException('Publisher unavailable.');
    if ($publisher && getenv('SOHUB_REMOTE_PUBLISHER') === '1') {
        $publisher->bindClient($editor->publisherProcess(), $client, $file, $channel);
    }
    if ($managed && $outbound && $sharing && $publisher) {
        // A single atomic frame through a private, inherited pipe. Only the
        // live controller holds this after the driver exits. No transcript or
        // interrupted command can be replayed by a replacement.
        $socket = lstat($ledger.'/'.$session->contact.'.sock');
        if (!$socket || ($socket['mode'] & 0170000) !== 0140000) throw new RuntimeException();
        $packet = json_encode(['contact'=>$session->contact, 'instance'=>$session->instance,
            'recipient'=>$session->recipient, 'deadline'=>$until, 'resume_thread'=>$log->threadKey(),
            'host'=>trim($credential), 'session'=>$sessionKey, 'socket'=>[$socket['dev'],$socket['ino']]],
            JSON_THROW_ON_ERROR)."\n";
        $pipe = fopen("php://fd/$fd", 'wb');
        if (!$pipe || strlen($packet)>2048 || fwrite($pipe,$packet)!==strlen($packet)) {
            throw new RuntimeException();
        }
        fclose($pipe);
        unset($packet);
        $checkpoint = true;
        if (getenv('SOHUB_RECOVER_SIGNALS') === '1') $session->supervised();
    }
    unset($sessionKey,$credential);
    if ($resuming) {
        // Reconfirm the exact device and instance before reporting availability.
        $session->verifyContact();
        fwrite(STDERR, "Original session verified by server.\n");
    }
    $turns = getenv('SOHUB_TURNS_FD');
    if ($checkpoint && is_string($turns) && ctype_digit($turns) && (int)$turns >= 3) {
        try {
            $prompt->attach($log->turnBuffer((int)$turns,$session));
        } catch (BindingUnavailable $pending) {
            // A missing local observation leaves the verified frame and
            // original turn buffer intact. Never submit from the buffer.
            throw $pending;
        } catch (Throwable $unrelated) {
            $checkpoint = false;
            throw $unrelated;
        }
    }
    $draft = $cancel = $permissions = null;
    if ($journal) {
        $target = new Sowapps\SoHub\Link\TmuxCancellation($session, $log, $stopping);
        $draft = new Sowapps\SoHub\Link\TmuxDraft($session, $log, $stopping);
        $host->enableCancellation($session, $editor->client->value, $target->supportsAutomatic(), resume: true,
            contextTarget: $target);
        $cancel = new Sowapps\SoHub\Link\Cancellation($host, $target, $session->contact, $session->instance);
        $permissions = new Sowapps\SoHub\Link\PermissionRelay($host,
            new Sowapps\SoHub\Link\TmuxPermission($session, $log, $stopping), $journal->record(...));
    }
    $link = new MachineLink($host, [$session->contact => $driver], $channel ? null : $prompt, $cancel, $draft, $permissions);
    // Only discovery and an identical, unconfirmed reply can use this policy.
    $retryDelays ??= [300000, 750000, 1500000, 3000000, ...array_fill(0, 17, 5000000)];
    $connectionChanged ??= null;
    $retry = static function (int $attempt) use (&$stop, $session, $log, $retryDelays, $connectionChanged): bool {
        if ($stop || !isset($retryDelays[$attempt - 1])) {
            return false;
        }
        $connectionChanged?->__invoke(false);
        usleep($retryDelays[$attempt - 1]);
        if ($stop || !$session->observe()) {
            return false;
        }
        $log->verify();
        return true;
    };
    $activity = getenv('SOHUB_SESSION_ACTIVITY') === '1' ? new \Sowapps\SoHub\Link\ActivityReporter(
        static fn (&$dialog) => \Sowapps\SoHub\Link\Activity::sample($log, $dialog),
        static function ($state, $incident, $milestones) use ($session, $client, $prompt, $input): void {
            // Adapter capabilities belong to this live input, never to the recovered turn.
            if ($input instanceof Sowapps\SoHub\Link\NativeQueue && $input->nativeQueue()) {
                $milestones['native_queue'] = true;
            }
            $session->report($client, $state, getenv('SOHUB_SESSION_SERVER') ?: null,
                getenv('SOHUB_SESSION_PROJECT') ?: null, $incident, $milestones);
            $prompt->reported($milestones);
        },
        $permissions ? static fn (string $dialog) =>
            \Sowapps\SoHub\Link\Activity::matchingOffer($permissions, $editor->client, $dialog) : null
    ) : null;
    $pollAt = $feedAt = 0;
    $wake = null;
    $cursor = null;
    $connected = true;
    echo "Session registered.\n";
    $clock = getenv('SOHUB_LEASE_FD');
    $lease = null;
    if ($checkpoint && $forge && is_string($clock) && ctype_digit($clock) && (int)$clock >= 3) {
        $lease = fopen("php://fd/$clock",'rb');
        if (!$lease || !stream_set_blocking($lease,false)) throw new RuntimeException();
    }
    $hints = null;
    $discovery = getenv('SOHUB_DISCOVERY_FD');
    if ($checkpoint && $forge && is_string($discovery) && ctype_digit($discovery) && (int)$discovery >= 3) {
        $hints = new Sowapps\SoHub\Link\DiscoverySignal(@fopen("php://fd/$discovery",'rb'));
    }
    $nextHistoryCheck = 0;
    while (!$stop) {
        if ($lease && ($extension = fgets($lease,16)) !== false) {
            if (!preg_match('/^\d{10}\n$/D',$extension)) throw new RuntimeException();
            $session->extend((int)$extension);
        }
        if (!$session->observe()) break;
        $log->verify();
        $publisher?->tick();
        try {
            $advanced = false;
            if ($hints?->ready() || hrtime(true) >= $pollAt || ($wake && $wake())) {
                $cursor = $link->poll($cursor, $retry, $advanced, $wake);
                // Include optional capture and notice work in the idle interval.
                $pollAt = $advanced || $cursor ? 0 : hrtime(true) + $host->idleSeconds() * 1_000_000_000;
                $connectionChanged?->__invoke(true);
                if (!$advanced && !$cursor && !$stop && $session->active()) $notices?->tick(time(), $host->idleSeconds());
            }
        } catch (LinkThrottled $refusal) {
            // Recheck identity, eligibility and deadline on a fresh poll.
            $cursor = $wake = null;
            sleep($refusal->seconds);
            continue;
        }
        for ($try = 1; ; ++$try) {
            try {
                if (!$channel && $prompt->relay($automatic)) {
                    $connectionChanged?->__invoke(true);
                    echo "Reply confirmed.\n";
                    $pollAt = 0;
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
        if (!$stop && !$channel && time() >= $nextHistoryCheck) {
            $prompt->readingHistory();
            $nextHistoryCheck = time() + 5;
        }
        $activity?->tick(time(), $host->idleSeconds(), $prompt->milestones());
        if ($feed && !$stop && time() >= $feedAt && $session->active()) {
            try {
                $feed->tick($host->idleSeconds());
                $unavailable = false;
            } catch (Throwable $failure) {
                if ($failure instanceof LinkThrottled) $feedAt = time() + $failure->seconds;
                // Publication failures must not stop ordinary correlated replies.
                if (!$unavailable) {
                    fwrite(STDERR, "Session synchronization delayed.\n");
                }
                $unavailable = true;
            }
        }
        // Check a held offer locally between polls, without shortening idle or server backoff.
        $delay = max(50000, min(500000, intdiv($pollAt - hrtime(true), 1000)));
        if (!$stop && $host->tickCapture($log,$session)) $delay = 5000;
        if ($hints) $hints->wait($delay);
        else usleep($delay);
    }
} catch (Throwable $failure) {
    if (!$checkpoint && !isset($session) && ($managed ?? false) && getenv('SOHUB_RECOVER_SIGNALS') === '1'
        && getenv('SOHUB_DRIVER_HANDOVER') === '1' && !($stop && !$interrupted)) {
        // A stalled local pane probe can fail before the private handover is read.
        // Only a controller with a complete frame can retry. No new enrollment.
        $status = 76;
    } elseif (!$checkpoint && ($resuming ?? false) && $managed && getenv('SOHUB_RECOVER_SIGNALS') === '1'
        && (!$stop || $interrupted)
        && ($failure instanceof LinkUnavailable || $failure instanceof LinkThrottled || $failure instanceof BindingUnavailable)) {
        // Only the controller can recover the previous complete frame.
        $status = 76;
    } elseif ($checkpoint && (!$stop || $interrupted) && $session?->active()
        && (!($resuming ?? false) || ($connected ?? false)
            || $failure instanceof LinkUnavailable || $failure instanceof LinkThrottled || $failure instanceof BindingUnavailable)) {
        // Only a source location, never the exception text, arguments or transcript.
        fwrite(STDERR, sprintf("Relay interruption at %s:%d.\n", basename($failure->getFile()), $failure->getLine()));
        fwrite(STDERR, "Reconnecting the same session.\n");
        $prompt->preserve();
        $status = 76;
    } else {
        fwrite(STDERR, "Link stopped. Check local binding, access and uncertain deliveries before restarting.\n");
        $status = 1;
    }
} finally {
    try {
        if ($interrupted && $checkpoint && $session?->active() && $status === 0) {
            $prompt->preserve();
            $status = 76;
            fwrite(STDERR, "Interrupted. Keeping the same registration.\n");
        }
        unset($publisher);
        if ($status !== 76) $session?->end();
    } catch (Throwable) {
        fwrite(STDERR, "Retirement unconfirmed. Verify or revoke this session on the host.\n");
        $status = 1;
    }
}
exit($status);
