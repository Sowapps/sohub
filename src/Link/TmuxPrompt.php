<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

use RuntimeException;
use Sowapps\SoHub\Protocol\ReceptionPolicy;
use Symfony\Component\Uid\Uuid;

final class TmuxPrompt implements BatchPrompt, DeliveryReadiness, PeerReadiness, DeliveryEvidence, SteeringStatus, NativeQueue,
    IncomingMessageReader, ReceptionTarget
{
    private ?array $settings = [];

    public function configureReception(?array $selection): void
    {
        $settings = $selection['settings'] ?? null;
        if (($selection['contact_point_id'] ?? null) !== $this->session->contact
            || ($selection['instance'] ?? null) !== $this->session->instance
            || !is_array($settings) || array_diff_key(ReceptionPolicy::defaults(), $settings)
            || !ReceptionPolicy::valid($settings)) $settings = null;
        if ($settings !== $this->settings) $this->unsupported = [];
        $this->settings = $settings;
    }

    public function reception(): TerminalReception
    {
        return new TerminalReception($this->settings, $this->incomingMcp, $this->images !== null,
            $this->images instanceof OriginalImageTransport);
    }
    /** @var list<array{turn: ClientTurn, files: int, queued: bool}> In exact native submission order. */
    private array $pending = [];
    private ?array $intent = null;
    private bool $introduced = false;
    private bool $uncertain = false;
    private array $unsupported = [];
    /** @var array<string,int> Advisory notice only, independent of the delivery queue. */
    private array $withheld = [];
    private ?array $crowded = null;

    private array $files = [];
    private ?TransferDirectory $transfer = null;
    /** @var array<string,array> Private file identities, also retained across relay replacement. */
    private array $transfers = [];
    /** @var array<string,int> Files of an uncertain submission, with the time to remove them. */
    private array $kept = [];
    private ?int $quiet = null;
    /** What someone left at the computer, by digest, since when, and when last seen. @var array{string,int,int}|null */
    private ?array $draft = null;
    private ?array $place = null;
    private ?string $historyState = null;
    /** @var list<int> Monotonic times of the last minute's local diagnostics. */
    private array $historyEvents = [];
    /** @var array{int,int}|null Size of the transcript and since when. */
    private ?array $still = null;
    private int $sampled = 0;
    private ?TurnBuffer $buffer = null;
    private ?array $ack = null;
    private ?array $late = null;
    private bool $preserve = false;
    private ?array $peer = null;
    private ?NativeTranscript $privateLog = null;
    private ?ClientTurn $privateTurn = null;
    private ?int $idleSince = null;
    private ?ClientTurn $requested = null;
    private ?string $blocked = null;
    /** Page progress belongs to the original envelope, independently of turn ownership. */
    private array $through = [];
    /** Bit mask of pages acknowledged as bytes, including across relay replacement. */
    private array $receivedPages = [];
    private array $receipts = [];

    // Never submit from the checkpoint. Replay only the normal, pinned transcript
    // reader from its original boundary. An intervening local input still wins.
    public function attach(TurnBuffer $buffer): void
    {
        $this->buffer = $buffer;
        $state = $buffer->read();
        $this->receivedPages = $state['receivedPages'] ?? [];
        if (!$state) {
            if ($this->pending || $this->peer) $this->save();
            return;
        }
        if ($this->pending || $this->peer) throw new RuntimeException('Duplicate handover.');
        $this->peer = $state['peer'] ?? null;
        if ($this->peer) {
            // Only a queued successor may coexist with its single, already received phone predecessor.
            if ($state['pending'] && (count($state['pending']) !== 1 || $this->log->editor->client !== AgentClient::Codex
                || !Uuid::isValid($this->peer['after'] ?? '') || $this->peer['running'] !== null
                || ($this->peer['predecessor'] ?? null) !== $state['pending'][0]['message']
                || $this->peer['offset'] < $state['pending'][0]['offset'] || $state['late'] || $state['ack'])) {
                throw new RuntimeException('Mixed audiences.');
            }
            $this->privateLog = clone $this->log;
            $this->privateTurn = $this->privateLog->restore($this->peer, true);
        }
        $this->ack = $state['ack'];
        $this->late = $state['late'];
        $this->intent = $state['intent'];
        $this->files = $state['files'];
        $this->transfers = $state['transfers'] ?? [];
        // Absent from a checkpoint written by the previous version.
        $this->kept = $state['kept'] ?? [];
        $this->withheld = $state['withheld'] ?? [];
        $this->receipts = $state['receipts'] ?? [];
        $this->through = $state['through'] ?? [];
        foreach ($state['pending'] as $entry) {
            if (isset($entry['through'])) $this->through[$entry['message']] = $entry['through'];
            unset($entry['incoming'], $entry['through']);
            $entry['turn'] = $this->log->restore($entry, !$this->pending);
            $this->pending[] = $entry;
        }
    }

    public function preserve(): void
    {
        $this->preserve = (bool)$this->buffer;
    }

    public function acknowledgement(): ?array
    {
        return $this->ack;
    }

    public function evidence(?array $ack, ?int $revision = null): void
    {
        if ($this->late && $revision !== null && ($this->ack['input']['evidence'] ?? null) === 'unknown') {
            $this->late['proof']['expected_revision'] = $revision;
        }
        $this->ack = $ack;
        $this->save();
    }

    private function save(): void
    {
        if (!$this->buffer) return;
        $pending = [];
        foreach ($this->pending as $entry) {
            if (!isset($entry['offset'])) throw new RuntimeException('Missing handover boundary.');
            unset($entry['turn']);
            $pending[] = $entry;
        }
        $this->buffer->save(['ack'=>$this->ack,'late'=>$this->late,'pending'=>$pending,
            'through'=>$this->through,'receivedPages'=>$this->receivedPages,'receipts'=>$this->receipts,
            'files'=>$this->files,'transfers'=>$this->transfers,'intent'=>$this->intent,
            'kept'=>$this->kept,'withheld'=>$this->withheld,'peer'=>$this->peer]);
    }

    // Both the immediate and delayed paths must retire the previous private audience.
    private function confirmed(): void
    {
        if (isset($this->late['replaced'])) $this->withheld[$this->late['replaced']] = time() + 60;
        $this->late = null;
    }

    // When the pane failed to show the input, only the matching native event
    // can upgrade the unknown attempt. No additional keypress is permitted.
    private function confirmLate(ClientTurn $turn): void
    {
        if ($this->ack || !$this->late || !$turn->received() || $this->late['message'] !== $turn->message) return;
        $this->ack = $this->late['proof'];
        $this->ack['expires_at'] = gmdate('Y-m-d\TH:i:s\Z', time()+3600);
        $this->confirmed();
        $this->save();
    }

    public function __construct(private readonly HostSession $session, private readonly NativeTranscript $log,
        private readonly ?ImageTransport $images = null,
        private readonly bool $steering = false, ?ClientTurn $recovered = null, ?array $boundary = null,
        private readonly bool $hubQueue = false, private readonly ?\Closure $stopping = null,
        private readonly bool $incomingMcp = false, private readonly ?string $transferLedger = null)
    {
        if ($recovered) {
            $this->pending[] = ['turn' => $recovered, 'files' => 0, 'queued' => !$recovered->received(),
                'message'=>$recovered->message, 'literal'=>$recovered->literal, 'running'=>null,
                'offset'=>$boundary['offset'] ?? null, 'after'=>$boundary['after'] ?? null];
        }
    }

    public function hubQueue(): bool
    {
        return $this->steering && $this->hubQueue;
    }

    public function nativeQueue(): bool
    {
        return $this->hubQueue() && $this->log->editor->client === AgentClient::Codex;
    }

    public function readyForQueue(string $delivery): bool
    {
        return $this->ready($delivery, native: true);
    }

    public function reviewQueue(?string $message): void
    {
        $this->requested = null;
        $this->blocked = null;
        if (!$this->hubQueue() || !$message) return;
        foreach ($this->pending as $entry) {
            if ($entry['turn']->message === $message) {
                $this->requested = $entry['turn'];
                return;
            }
        }
        // The driver may have lost the reader. A screen alone cannot prove receipt.
        $this->blocked = $message;
    }

    public function blocked(string $message, string $contact, string $instance): void
    {
        if ($this->hubQueue() && $contact === $this->session->contact && $instance === $this->session->instance) {
            $this->blocked ??= $message;
        }
    }

    // Advisory only. Never recall a queued draft, press a key or infer a receipt here.
    private function obstruction(): array
    {
        $turn = $this->requested;
        if ($turn && ($turn->received() || $turn->complete())) $turn = null;
        $message = $turn?->message ?? $this->blocked;
        if (!$message) return [];
        $editor = $this->log->editor;
        $reason = 'unconfirmed';
        if (!$this->late && !$this->ack && !$this->peer && !$this->intent && ($frame = $editor->frame())) {
            $queue = $this->queue();
            $codex = $editor->client === AgentClient::Codex;
            $plain = preg_replace('/\x1b\[[0-9;:]*m/', '', $frame[0]);
            if ($codex && $queue && $editor->client->matches(...[...$frame, null, true, $queue])) {
                // This Codex build offers only editing of the last Tab entry. That would remove it.
                $reason = $turn ? 'unsupported' : 'queue';
            } elseif ($codex && str_contains($plain, 'shift+← edit last queued message')) {
                $reason = 'queue';
            } elseif (!$turn && !$queue && !$editor->client->matches(...[...$frame, null, true])
                && !$editor->client->matches(...[...$frame, null])) {
                $reason = 'editor';
            }
        }
        return ['steer_blocked_message'=>$message, 'steer_reason'=>$reason];
    }

    private function clearImages(int $from = 0): void
    {
        foreach (array_splice($this->files, $from) as $file) {
            $this->removeTransfer($file);
        }
    }

    public function __destruct()
    {
        if (!$this->preserve) $this->clearImages();
        if (!$this->preserve) foreach (array_keys($this->kept) as $file) $this->removeTransfer($file);
    }

    private function removeTransfer(string $file): void
    {
        TransferDirectory::remove($file, $this->transfers[$file] ?? null);
        unset($this->transfers[$file]);
    }

    private function transferDigest(string $file): ?string
    {
        return $this->transfers[$file]['digest'] ?? null;
    }

    private function directory(): ?TransferDirectory
    {
        return $this->transfer ??= TransferDirectory::resolve($this->transferLedger, $this->session->contact);
    }

    private function store(string $extension, string $bytes): string
    {
        $stored = $this->directory()?->store($extension, $bytes);
        if (!$stored) throw new LinkUnavailable('Private transfer unavailable.');
        [$file, $proof] = $stored;
        $this->files[] = $file;
        $this->transfers[$file] = $proof;
        return $file;
    }


    // A guide changes the current answer. A normal message goes after that
    // answer, even when submitted during a locally initiated Codex task.
    private function running(?int $guideAt, bool $native = false): ?string
    {
        // The server marks a message as guidance only for a session registered with it. This mark wins over the
        // option of a relay started earlier: refusing it would hold the message, and all the next ones, for ever.
        // Only a separate, explicit native offer bypasses the hub's idle wait.
        if (((!$this->steering || ($this->hubQueue() && !$native)) && $guideAt === null) || $this->intent || $this->uncertain) {
            return null;
        }
        $claude = $this->log->editor->client === AgentClient::Claude;
        // Claude has a single native queue that joins the current turn. Only explicit guidance may use it.
        if ($claude && $guideAt === null) {
            return null;
        }
        $root = $this->log->running($guideAt ?? (time()+1));
        // An empty idle editor wins over an unfinished record, for example after a slash command.
        if ($claude && $root && $this->log->editor->matches()) {
            return null;
        }
        $head = $this->pending[0]['turn'] ?? null;
        if (!$root || ($head && !$head->acceptsGuidance($root) && !$head->waitingAfter($root))) {
            return null;
        }
        if ($guideAt !== null && $head && !$claude && !$this->log->settled()) return null;
        // The current audience controls the reply, not the requested timing.
        // Never overtake an earlier input already in the native client.
        return $guideAt !== null && $this->queue() ? null : $root;
    }

    // Never move a local draft or scroll position for a mixed turn. When
    // guidance could replace a reader, let it catch up on local input first.
    private function protectEditor(?int $guideAt): bool
    {
        if ($this->hubQueue()) return true;
        $head = $this->pending[0]['turn'] ?? null;
        return $head && $this->log->editor->client === AgentClient::Codex
            && ($head->requiresFollowUp() || ($guideAt !== null && !$this->log->settled()));
    }

    public function reported(array $milestones): void
    {
        $message = $milestones['withheld_message'] ?? null;
        $changed = $message !== null && isset($this->withheld[$message]);
        if ($changed) unset($this->withheld[$message]);
        foreach ($this->receipts as $key => $queue) {
            if (isset($milestones[$key], $queue[$milestones[$key]])) {
                unset($this->receipts[$key][$milestones[$key]]);
                $changed = true;
            }
        }
        // A replacement driver must not report an acknowledged notice again.
        if ($changed) $this->save();
    }

    public function pairedReader(array $process): bool
    {
        return $this->incomingMcp && $this->session->binding === $this->log->editor->target
            && $this->session->active() && (!$this->stopping || !($this->stopping)())
            && $process === $this->log->editor->publisherProcess();
    }

    private function original(string $contact, string $message, array $process): ?array
    {
        if ($this->settings === null || $contact !== $this->session->contact || !$this->pairedReader($process)) return null;
        $original = $this->session->original($message);
        return $this->pairedReader($process) ? $original : null;
    }

    private function temporary(string $extension, string $bytes): ?string
    {
        // Late reads never join an unrelated turn. Resolve the local setting afresh for each tool call.
        if (count($this->kept) >= 16) return null;
        $directory = TransferDirectory::resolve($this->transferLedger, $this->session->contact);
        $stored = $directory?->store($extension, $bytes);
        if (!$stored) return null;
        [$file, $proof] = $stored;
        $this->transfers[$file] = $proof;
        $this->kept[$file] = time() + 30;
        $this->save();
        return $file;
    }

    public function photo(string $contact, string $message, array $process, string $image): ?array
    {
        $part = $this->original($contact, $message, $process)['images'][$image] ?? null;
        if (!$part || !$this->images instanceof OriginalImageTransport) return null;
        [$extension, $bytes] = $this->images->originalImage($image, ...$part);
        if (!$this->pairedReader($process)) return null;
        $mode = $this->reception()->open('image', strlen($bytes));
        if ($mode === 'refuse') return null;
        $digest = hash('sha256', $bytes);
        $requested = $this->reception()->explain('image', strlen($bytes))['requested'];
        if ($mode === 'inline' && $requested !== 'auto') {
            return ['id'=>$message, 'image_id'=>$image, 'extension'=>$extension, 'digest'=>$digest,
                'data'=>base64_encode($bytes)];
        }
        $file = $this->pending[0]['photos'][$image] ?? null;
        if (!$file || $this->pending[0]['message'] !== $message || $this->transferDigest($file) !== $digest
            || !TransferDirectory::matches($file, $this->transfers[$file] ?? null)) {
            if (!$file = $this->temporary($extension, $bytes)) return null;
        }
        return ['id'=>$message, 'image_id'=>$image, 'path'=>$file, 'digest'=>$digest]
            + ($mode === 'file' ? ['mode'=>'file'] : []);
    }

    public function readMessage(string $contact, string $message, array $process, int $page, callable $deliver): bool
    {
        $through = $this->through[$message] ?? 0;
        if ($page < 1 || $page > 5 || $page > $through + 1) return false;
        $original = $this->original($contact, $message, $process);
        $pages = $original['pages'] ?? [];
        if (!isset($pages[$page-1])) return false;
        $inline = true;
        $rows = $pages[$page-1];
        foreach ($rows as $index=>$row) {
            $text = $original['rows'][$row['id']]['text'];
            $mode = $this->reception()->open(ReceptionPolicy::kind($text), strlen($text));
            if ($mode === 'refuse') return false;
            if ($mode === 'file') {
                if (!$file = $this->temporary('txt', $row['text'])) return false;
                $rows[$index]['file'] = ['path'=>$file, 'digest'=>$this->transferDigest($file)];
                unset($rows[$index]['text']);
                $inline = false;
            }
        }
        if (!$this->pairedReader($process) || !$deliver($rows, count($pages))
            || !$this->pairedReader($process)) return false;
        $this->through[$message] = max($through, $page);
        if (count($this->through) > 128) {
            unset($this->receivedPages[array_key_first($this->through)]);
            array_shift($this->through);
        }
        // Pre-policy checkpoints only ever acknowledged actual text.
        $mask = $this->receivedPages[$message] ?? ((1 << $through) - 1);
        $bit = 1 << ($page - 1);
        $mask = $this->receivedPages[$message] = $inline ? $mask | $bit : $mask & ~$bit;
        if ($inline && $mask === (1 << count($pages)) - 1) {
            $this->receipt('retrieved_message', $message);
            foreach ($this->pending as $index => $entry) {
                if ($entry['message'] === $message && isset($entry['read'])) $this->pending[$index]['read'] = true;
            }
        }
        $this->save();
        return true;
    }

    // Keep advisory receipts bounded even while activity reporting is offline.
    private function receipt(string $key, string $message): void
    {
        $this->receipts[$key][$message] = true;
        if (count($this->receipts[$key]) > 128) array_shift($this->receipts[$key]);
    }

    private function reference(int $index): bool
    {
        $entry = $this->pending[$index];
        if (!isset($entry['read']) || isset($entry['referenced']) || !$entry['turn']->received()) return false;
        $this->receipt('referenced_message', $entry['message']);
        $this->pending[$index]['referenced'] = true;
        return true;
    }

    // Never infer an individual receipt from the activity of the session.
    public function milestones(): array
    {
        if ($this->uncertain) {
            $id = $this->requested?->message ?? $this->blocked;
            return $id ? ['steer_blocked_message'=>$id,'steer_reason'=>'unconfirmed'] : [];
        }
        $result = $this->obstruction();
        foreach ($this->withheld as $message => $until) {
            if ($until < time()) unset($this->withheld[$message]);
            else {
                $result['withheld_message'] = $message;
                break;
            }
        }
        $changed = false;
        foreach (array_slice($this->pending, 0, 32) as $index => $entry) {
            if ($this->reference($index)) $changed = true;
            $turn = $entry['turn'];
            if ($turn->complete() || $turn->superseded()) continue;
            if ($turn->received()) {
                // A pointer alone proves only that the client received the reference.
                // Older checkpoints have the private file cue but no explicit flag.
                if (!($entry['read'] ?? true) || str_contains($turn->literal,
                    '[SoHub '.$turn->message.'] "Full message from the phone, read it entirely in this file:\n/')) continue;
                $result['started_message'] ??= $turn->message;
            } elseif ($entry['queued'] && ($this->late['message'] ?? null) !== $turn->message) {
                $result['queued_messages'][] = $turn->message;
            }
        }
        foreach ($this->receipts as $key => $queue) {
            if ($queue) $result[$key] = array_key_first($queue);
        }
        if ($changed) $this->save();
        return $result;
    }

    private function queue(): array
    {
        $items = [];
        foreach ($this->pending as $entry) {
            if (!$entry['turn']->received()) {
                $items[] = $entry['turn']->literal;
            }
        }
        return $items;
    }

    // Keep only the last label and at most twelve timestamps. A noisy pane cannot fill the relay log.
    private function traceHistory(string $state): void
    {
        if ($state === $this->historyState) return;
        $now = hrtime(true);
        while ($this->historyEvents && $this->historyEvents[0] <= $now - 60_000_000_000) {
            array_shift($this->historyEvents);
        }
        if (count($this->historyEvents) >= 12) return;
        $this->historyEvents[] = $now;
        $this->historyState = $state;
        @fwrite(STDERR, 'Terminal history '.time().' '.$state."\n");
    }

    /** Only an unchanged, unobserved history qualifies. Never submit in the poll that closes it. */
    public function readingHistory(bool $immediate = false): bool
    {
        $editor = $this->log->editor;
        $place = $editor->scrolled($state);
        $this->traceHistory($state);
        if ($place !== null) {
            // The editor was hidden. Neither draft age nor transcript inactivity carries across that gap.
            $this->draft = $this->still = null;
        }
        if ($this->forgotten($this->place, $editor::abandoned($place) ? $place : null, $immediate ? 10 : 60)) {
            $this->place = null;
            $allowed = fn () => (!$this->stopping || !($this->stopping)()) && $this->session->active();
            $result = 'refused';
            if ($allowed() && $this->session->binding === $editor->target) {
                $this->log->verify();
                try {
                    if ($editor->resumeHistory(hrtime(true) + 500_000_000, $place, $allowed)) $result = 'resumed';
                } catch (\RuntimeException) {
                    // Reobserve on a later poll. A missing receipt never authorizes a key.
                    $result = 'unconfirmed';
                }
            }
            $this->traceHistory('automatic '.$result);
        }
        return $place !== null;
    }

    // A text or a scroll position left at the computer must never hold the phone for ever. It counts as left once
    // nothing has changed there, the cursor included, for a minute, or ten seconds for an immediate delivery.
    private function forgotten(?array &$left, ?string $what, int $seconds): bool
    {
        if ($what === null) {
            $left = null;
            return false;
        }
        $mark = hash('sha256', $what);
        // An observation interrupted for a while proves nothing about the time between.
        if (($left[0] ?? null) !== $mark || time() - $left[2] > 30) $left = [$mark, time(), time()];
        $left[2] = time();
        return time() - $left[1] >= $seconds;
    }

    private function leftDraft(?int $guideAt): ?string
    {
        $draft = $this->log->editor->draft();
        $forgotten = $this->forgotten($this->draft, $draft, $guideAt !== null ? 10 : 60);
        if ($draft === null || $guideAt !== null) return $forgotten ? $draft : null;
        // Claude hides its busy hint while text is present. An ordinary message then waits for the end of the turn.
        // A command such as /model can leave a turn without its end: three minutes without any record settle it.
        $size = $this->log->size();
        if (($this->still[0] ?? null) !== $size) $this->still = [$size, time()];
        return $forgotten && ($this->log->running(time()+1) === null || time() - $this->still[1] >= 180) ? $draft : null;
    }

    private function available(): bool
    {
        if ($this->peer || $this->late || $this->ack) return false;
        $this->log->verify();
        return !$this->uncertain && !$this->intent && $this->session->binding === $this->log->editor->target
            && $this->session->active();
    }

    public function ready(?string $delivery = null, ?int $guideAt = null, bool $native = false): bool
    {
        if ($this->settings === null) return false;
        if ($native && ($guideAt !== null || !$this->nativeQueue())) return false;
        if (($delivery !== null && isset($this->unsupported[$delivery])) || !$this->available()) return false;
        if ($delivery !== null) {
            if ($this->readingHistory($guideAt !== null)) return false;
            $protected = $this->protectEditor($guideAt);
            // Follow the text during a turn as well, so that a series does not start its wait again each time.
            if (!$protected) $draft = $this->leftDraft($guideAt);
        }
        // Do not scan the idle transcript window on every busy queue check.
        $root = $this->running($guideAt, $native);
        if (!$root && !$this->pending && $this->log->idle()) {
            return $this->log->editor->matches() || isset($draft);
        }
        if ($delivery === null || $root === null) return false;
        $queue = $this->queue();
        if (!$this->log->editor->matches(null, true, $queue)) return isset($draft);
        // A narrow or changing frame can recover before the turn ends.
        // Recheck the size without fetching a second copy of any attachment.
        return $this->log->editor->client === AgentClient::Claude || !$this->crowded || $this->crowded[0] !== $delivery || $this->crowded[1] !== $root
            || $this->log->editor->room($this->crowded[2], $queue);
    }

    public function acceptsBatch(): bool
    {
        return true;
    }

    public function readyForPeer(): bool
    {
        return $this->peerSlot($after);
    }

    private function peerSlot(?string &$after): bool
    {
        if (!$this->available() || ($this->stopping && ($this->stopping)())) return false;
        // Never recall, append to or overtake another queued input. Claude's queue steers
        // the active turn, so only its normal idle editor can accept a private notice.
        $after = $this->running(null, true);
        $editor = $this->log->editor;
        if ($after === null) return !$this->pending && $this->log->idle() && $editor->matches();
        return $editor->client === AgentClient::Codex
            && (!$this->pending || (count($this->pending) === 1 && $this->pending[0]['turn']->received()))
            && $editor->matches(null, true);
    }

    private function submitPeer(SubmissionRequest $request): Submission
    {
        if ($request->guideAt !== null || !$this->peerSlot($after) || !$this->session->observe()) return Submission::Deferred;
        $editor = $this->log->editor;
        $literal = $editor->literal($request);
        if (!$literal || ($after && !$editor->room(mb_strwidth($literal), []))) return Submission::Deferred;
        // Each read seeks to its own cursor on the same pinned stream. A private follow-up
        // starts at EOF and skips the running root. It never advances the phone reader.
        $this->privateLog = clone $this->log;
        $this->privateTurn = $after ? $this->privateLog->followUp($request, $literal, $after)
            : $this->privateLog->begin($request, $literal);
        $this->peer = ['offset'=>$this->privateLog->position(), 'message'=>$request->message,
            'literal'=>$literal, 'running'=>null, 'after'=>$after, 'at'=>time(),
            'predecessor'=>$this->pending[0]['message'] ?? null];
        $this->save();
        $outcome = $editor->submit($this->session, $request, $this->log, $after,
            stage: function (?string $value): void {
                $this->peer['staged'] = $value;
                $this->save();
            });
        if ($outcome === Submission::Deferred) $this->forgetPeer();
        if (!$after || $outcome !== Submission::Transmitted) return $outcome;

        // A successful Tab alone proves neither queue admission nor consumption.
        // A fast client may already have consumed the notice before the next frame.
        $limit = hrtime(true) + 2_000_000_000;
        do {
            $this->readPeer();
            if (!$this->privateTurn) return Submission::Unknown;
            if ($this->privateTurn->received()) return Submission::Transmitted;
            if ($this->log->running(time()+1) === $after && $editor->matches(null, true, [$literal])
                && $this->log->running(time()+1) === $after) {
                $this->peer['receipt'] = 'queued';
                $this->save();
                return Submission::Transmitted;
            }
            usleep(50000);
        } while (hrtime(true) < $limit);
        return Submission::Unknown;
    }

    public function submitIfIdle(SubmissionRequest $request): Submission
    {
        if ($request->channel === 'peer') return $this->submitPeer($request);
        if ($this->peer) return Submission::Deferred;
        $from = count($this->files);
        $draft = $this->late || $this->ack || $this->uncertain || $this->intent || $this->protectEditor($request->guideAt)
            ? null : $this->leftDraft($request->guideAt);
        $aside = $draft !== null && $this->log->editor->stash($draft);
        try {
            return $result = $this->submitGuarded($request, $from);
        } finally {
            $this->transfer = null;
            if (($result ?? null) === Submission::Deferred || (!isset($result) && !$this->uncertain && !$this->late)) {
                $this->clearImages($from);
                if ($aside) $this->log->editor->unstash();
                // Nothing left after all. Leave this text alone for a while instead of moving it again and again.
                if ($draft !== null) $this->draft = [hash('sha256', $draft), time() + 240, time()];
            }
        }
    }

    private function submitGuarded(SubmissionRequest $request, int $from): Submission
    {
        if (!$this->ready($request->delivery, $request->guideAt, $request->nativeQueue)) return Submission::Deferred;
        $batch = (bool) $request->following;
        $envelope = new TerminalEnvelope($this->reception(), $this->images, $this->log->editor->literal(...), $this->store(...));
        try {
            $prepared = $envelope->prepare($request);
        } catch (\RuntimeException) {
            // Staging is reversible. No native input has been attempted.
            return Submission::Deferred;
        }
        $literal = null;
        if ($prepared !== null) {
            [$request, $pointer] = $prepared;
            $literal = $this->log->editor->literal($request);
        }
        if ($literal === null) {
            // Unsupported immutable content stays pending without a dispatch loop.
            if (count($this->unsupported) >= 1024) {
                array_shift($this->unsupported);
            }
            // A different local directory can shorten a file cue on a later attempt.
            if (!$batch && ($prepared === null || count($this->files) === $from)) $this->unsupported[$request->delivery] = true;
            return Submission::Deferred;
        }
        if (time() >= $request->deadline || !$this->ready($request->delivery, $request->guideAt, $request->nativeQueue)) {
            return Submission::Deferred;
        }
        $running = $this->running($request->guideAt, $request->nativeQueue);
        if ($this->pending && !$running) {
            return Submission::Deferred;
        }
        $followUp = $running && $request->guideAt === null;
        $queue = $this->queue();
        $intro = !$this->introduced ? $this->log->editor->literal($request, true) : $literal;
        $introduce = $intro !== $literal && (!$running || ($this->log->editor->client === AgentClient::Codex
            && $this->log->editor->room(mb_strwidth($intro), $queue)));
        if ($introduce) $literal = $intro;
        if ($running && $this->log->editor->client === AgentClient::Codex && !$this->log->editor->room(mb_strwidth($literal), $queue)) {
            // Do not download the same images repeatedly while the queue is full.
            // A deferred group may return as one smaller message.
            if (!$batch) $this->crowded = [$request->delivery, $running, mb_strwidth($literal)];
            return Submission::Deferred;
        }
        $this->uncertain = true;
        $claude = $this->log->editor->client === AgentClient::Claude;
        $since = $this->log->size();
        $cursor = $this->log->position();
        $turn = match (true) {
            $followUp => $this->log->followUp($request, $literal, $this->pending ? null : $running),
            $running !== null => $this->log->join($request, $literal, $running, (bool) $this->pending),
            default => $this->log->begin($request, $literal),
        };
        $offset = $this->log->position();
        $previous = $this->pending;
        $files = count($this->files) - $from;
        $private = false;
        if (!$followUp && !$claude && $this->pending) {
            // A guide replaces the active reply target. Keep its images.
            $this->reference(0);
            $prior = array_shift($this->pending);
            $files += $prior['files'];
            // A phone intervention cannot turn an answer involving keyboard input into a public reply.
            $private = ($prior['private'] ?? false) || $prior['turn']->requiresFollowUp();
        }
        $this->pending[] = $pointer + ['turn'=>$turn, 'files'=>$files, 'queued'=>(bool)$followUp, 'private'=>$private,
            'offset'=>$offset,'message'=>$request->message,'literal'=>$literal,
            'running'=>$followUp ? null : $running, 'after'=>$followUp && !$this->pending ? $running : null];
        // If interrupted before the evidence is prepared, wait for the real
        // input in the log. The dispatch revision is still current.
        $this->late = ['message'=>$request->message, 'until'=>$request->deadline, 'proof'=>[
            'request_id'=>(string)Uuid::v4(), 'expected_revision'=>$request->revision,
            'input'=>['delivery_id'=>$request->delivery,'attempt_id'=>$request->attempt,'evidence'=>'transmitted']]];
        if ($private) $this->late['replaced'] = $prior['message'];
        $this->save();
        $result = $this->log->editor->submit($this->session, $request, $this->log, $running, $queue, $introduce,
            function (?string $value): void {
                $this->late['staged'] = $value;
                $this->late['staged_at'] = time();
                $this->save();
            });
        if ($result->needsObservation(isset($this->late['staged']), $claude && $previous)) {
            // Keep both readers. Only the exact native input confirms it. Never send another key.
            $this->uncertain = false;
            return $result;
        }
        if ($result !== Submission::Transmitted) {
            $this->log->resume($cursor);
            $this->uncertain = false;
            $this->pending = $previous;
            $this->late = null;
            if ($result === Submission::Unknown) {
                foreach (array_splice($this->files, $from) as $file) {
                    $this->kept[$file] = time() + 900;
                }
            }
            $this->clearImages($from);
            $this->save();
            return $result;
        }
        $limit = hrtime(true) + 3_000_000_000;
        do {
            // The queue can drain before the first frame is captured.
            // Read in order, preserving earlier answers until confirmed.
            foreach ($this->pending as $index => $entry) {
                if (!$entry['turn']->complete()) {
                    // A long local task leaves more than one read window
                    // before the first queued receipt. Catch up in order so
                    // a drain is never judged from a stale cursor.
                    do {
                        $before = $this->log->position();
                        $this->log->read($entry['turn']);
                    } while (!$entry['turn']->complete() && $this->log->position() > $before
                        && hrtime(true) < $limit);
                    if ($entry['turn']->complete() && isset($this->pending[$index+1])) {
                        $this->pending[$index]['end'] = $this->log->position();
                        $this->pending[$index+1]['offset'] = $this->log->position();
                    }
                    if (!$entry['turn']->complete()) {
                        break;
                    }
                }
            }
            $confirmed = $turn->received() || ($claude && $running && $this->log->enqueued($literal, $since));
            if (!$confirmed && $running) {
                $at = $request->guideAt ?? (time()+1);
                $root = $this->log->running($at);
                if ($followUp && $root) {
                    $remaining = CodexQueue::remaining(array_column($this->pending, 'turn'), $root);
                    $confirmed = $remaining && $this->log->editor->matches(null, true, $remaining);
                } elseif (!$followUp && $root === $running) {
                    $confirmed = $this->log->editor->queued($literal);
                }
                $confirmed = $confirmed && $root === $this->log->running($at);
            }
            if ($confirmed) {
                if ($this->hubQueue() && !$claude && !$turn->received()) {
                    $this->pending[array_key_last($this->pending)]['queued'] = true;
                }
                $this->confirmed();
                if ($introduce) $this->introduced = true;
                $this->uncertain = false;
                return Submission::Transmitted;
            }
            usleep(50000);
        } while (hrtime(true) < $limit);
        $this->uncertain = false;
        return Submission::Unknown;
    }

    private function retired(string $evidence): void
    {
        $this->ack = $this->late['proof'];
        $this->ack['input']['evidence'] = $evidence;
        $this->ack['expires_at'] = gmdate('Y-m-d\TH:i:s\Z', time()+3600);
        $this->late = null;
        $this->pending = [];
        $this->clearImages();
        $this->save();
        fwrite(STDERR, $evidence === 'deferred' ? "Interrupted paste withdrawn before submission. Returned to the queue.\n"
            : "Interrupted paste withdrawn, then another input was submitted. No replay.\n");
    }

    private function forgetPeer(): void
    {
        $this->privateLog = $this->privateTurn = $this->idleSince = $this->peer = null;
        $this->save();
    }

    private function readPeer(): void
    {
        $turn = $this->privateTurn;
        if (!$turn) return;
        try {
            $this->privateLog->read($turn);
            if ($turn->received() && ($this->peer['receipt'] ?? null) !== 'consumed') {
                $this->peer['receipt'] = 'consumed';
                $this->save();
            }
        } catch (\UnexpectedValueException) {
            // A competing input or aborted turn is private too. Wait for a stable idle editor.
            $this->privateTurn = null;
        }
    }

    // No phone guidance can join a private turn. A replacement reads the same boundary
    // without retyping the notice, replying to the phone or reporting phone milestones.
    private function drainPeer(): void
    {
        $this->readPeer();
        $turn = $this->privateTurn;
        if ($turn?->complete()) {
            $this->forgetPeer();
            return;
        }
        if (isset($this->peer['staged']) && !$turn?->received() && time() - $this->peer['at'] < 60
            && str_starts_with($this->peer['literal'], $this->peer['staged'])) {
            $this->log->editor->retract($this->peer['staged'], $this->log, function (): void {
                unset($this->peer['staged']);
                $this->save();
            });
        }
        if (!$this->log->idle() || !$this->log->editor->matches() || ($turn && !$this->privateLog->settled())) {
            $this->idleSince = null;
            return;
        }
        $this->idleSince ??= time();
        if (time() - $this->idleSince >= 15) $this->forgetPeer();
    }

    /** Call only after a successful host acknowledgement. Reuse an unconfirmed intent. */
    public function relay(callable $send): bool
    {
        if ($this->uncertain || !$this->session->active()) {
            throw new RuntimeException('Session requires local review.');
        }
        if ($this->ack) return false;
        $this->log->verify();
        if ($this->peer && !$this->pending) {
            $this->drainPeer();
            return false;
        }
        foreach ($this->kept as $file => $until) {
            if ($until < time()) {
                $this->removeTransfer($file);
                unset($this->kept[$file]);
            }
        }
        $turn = $this->pending[0]['turn'] ?? null;
        if (!$turn) {
            return false;
        }
        $this->uncertain = true;
        try {
            $this->log->read($turn);
        } catch (\UnexpectedValueException $error) {
            if (isset($this->late['retired_at']) && $this->late['message'] === $turn->message) {
                // Another text was submitted just after the withdrawal. It could hold a part of ours: never send again.
                $this->uncertain = false;
                $this->retired('failed');
                return false;
            }
            // A mismatched or interrupted native turn may never be published.
            $this->pending = [];
            $this->late = $this->intent = null;
            $this->clearImages();
            $this->save();
            throw $error;
        }
        $this->uncertain = false;
        // Claude writes nothing when a turn is stopped before any answer, and puts its text back into the
        // editor. Fifteen seconds of an empty editor without the busy hint, and nothing left to read,
        // prove that no answer is coming. The following messages must not wait for ever.
        $claude = $this->log->editor->client === AgentClient::Claude;
        // Any answer or tool since the input means work: its end then comes from the records alone.
        if (time() - $this->sampled > 5) $this->quiet = null;
        $this->sampled = time();
        if ($claude && !$turn->complete() && !$turn->worked() && ($this->late['message'] ?? null) !== $turn->message && $this->log->settled()
            && $this->log->editor->matches()) {
            $this->quiet ??= time();
            if (time() - $this->quiet >= 15) {
                $turn->abandon();
                $this->quiet = null;
            }
        } else {
            $this->quiet = null;
        }
        if (isset($this->late['staged']) && !$turn->received() && $this->late['message'] === $turn->message
            && count($this->pending) === 1 && $this->late['staged_at'] >= time()-86400
            && str_contains($this->late['staged'], '[SoHub '.$turn->message.']')
            && str_starts_with($turn->literal, $this->late['staged'])
            && $this->log->editor->retract($this->late['staged'], $this->log, function (): void {
                unset($this->late['staged']);
                $this->save();
            })) {
            // The editor is empty, but a person may have pressed Enter at that very moment. The client then writes the
            // input at once. Wait for it before saying that nothing left.
            $this->late['retired_at'] = time();
            $this->save();
            return false;
        }
        if (isset($this->late['retired_at']) && $this->late['message'] === $turn->message && !$turn->received()) {
            if ($turn->complete()) {
                $this->retired('failed');
            } elseif (time() - $this->late['retired_at'] >= 4 && !$this->log->enqueued($turn->literal, $this->pending[0]['offset'] ?? 0)) {
                // The hub may hand the message over again. A paste merely left without Enter stays a failure.
                $this->retired('deferred');
            }
            return false;
        }
        // A crash can also precede the very first keystroke. Only retire
        // this observation after expiry and complete, positive idle evidence.
        if ($this->late && $this->late['message'] === $turn->message && !$turn->received()
            && count($this->pending) === 1 && time() >= $this->late['until']
            && $this->log->idle() && $this->log->editor->matches()) {
            $this->late = null;
            $this->pending = [];
            $this->clearImages();
            $this->save();
            fwrite(STDERR,"Expired attempt without a native receipt.\n");
            return false;
        }
        $this->confirmLate($turn);
        if (!$this->ack && $this->late && $this->late['message'] === $turn->message && $claude && $turn->complete()) {
            // Still staged means Enter was never attempted. Taken back means the client had it.
            // Neither: the outcome stays unknown at the hub and is never replayed.
            if (isset($this->late['staged']) || $turn->taken()) {
                $this->ack = $this->late['proof'];
                if (isset($this->late['staged'])) $this->ack['input']['evidence'] = 'failed';
                $this->ack['expires_at'] = gmdate('Y-m-d\TH:i:s\Z', time()+3600);
            }
            $this->late = null;
            $this->save();
        }
        if ($this->ack) return false;
        if (!$turn->complete()) {
            return false;
        }
        if ($turn->merged() && !$turn->superseded() && isset($this->pending[1])) {
            // The next phone message joined this turn. Its single answer goes there.
            $skipped = true;
        } elseif ($turn->superseded() || $turn->merged() || ($this->pending[0]['private'] ?? false)) {
            // Local input or a later envelope with no pinned reader. Never guess its audience.
            $this->withheld[$turn->message] = time() + 60;
            $skipped = true;
        } else {
            if ($this->intent && strtotime($this->intent['expires_at']) <= time()) {
                // Receipt unknown. Never change an expired reply into a new send.
                fwrite(STDERR,"Reply confirmation expired. No new send.\n");
                $this->intent = null;
                $skipped = true;
            } else {
                $this->intent ??= ['request_id' => (string) Uuid::v4(),
                    'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 300),
                    'input' => ['in_reply_to' => $turn->message,
                        'content' => ['type' => 'text', 'version' => 1, 'text' => $turn->answer()]]];
                if ($this->intent['input']['in_reply_to'] !== $turn->message
                    || $this->intent['input']['content']['text'] !== $turn->answer()) {
                    throw new RuntimeException('Different recovered answer.');
                }
                $this->save();
                $send($this->intent);
                $this->intent = null;
            }
        }
        $this->reference(0);
        $done = array_shift($this->pending);
        $count = $done['files'];
        if ($turn->merged() && $this->pending) {
            $this->pending[0]['files'] += $count;
            $count = 0;
        }
        foreach (array_splice($this->files, 0, $count) as $file) {
            $this->removeTransfer($file);
        }
        if ($this->pending) {
            $this->pending[0]['offset'] = $done['end'] ?? $this->log->position();
        }
        $this->save();
        return !$turn->superseded() && !isset($skipped);
    }
}
