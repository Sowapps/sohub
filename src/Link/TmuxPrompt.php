<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

use RuntimeException;
use Symfony\Component\Uid\Uuid;

final class TmuxPrompt implements GuardedPrompt
{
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

    public function __construct(private readonly TmuxSession $session, private readonly NativeTranscript $log,
        private readonly ?ImageTransport $images = null,
        private readonly bool $steering = false, ?ClientTurn $recovered = null)
    {
        if ($recovered) {
            $this->pending[] = ['turn' => $recovered, 'files' => 0, 'queued' => !$recovered->received()];
        }
    }

    private function clearImages(int $from = 0): void
    {
        foreach (array_splice($this->files, $from) as $file) {
            @unlink($file);
        }
    }

    public function __destruct()
    {
        $this->clearImages();
    }

    private function download(SubmissionRequest $request): ?SubmissionRequest
    {
        if (!$this->images || !$this->ready($request->delivery, $request->guideAt)) {
            return null;
        }
        $start = count($this->files);
        $mask = umask(0077);
        try {
            foreach ($request->images as $image) {
                [$extension, $bytes] = $this->images->image($image, $request->attempt);
                $file = '/tmp/sohub-'.bin2hex(random_bytes(16)).'.'.$extension;
                $handle = fopen($file, 'xb');
                if (!$handle) {
                    return null;
                }
                $this->files[] = $file;
                try {
                    if (fwrite($handle, $bytes) !== strlen($bytes)) {
                        return null;
                    }
                } finally {
                    fclose($handle);
                }
            }
            return $request->withPaths(array_slice($this->files, $start));
        } catch (\Throwable) {
            return null;
        } finally {
            umask($mask);
        }
    }

    // A guide changes the current answer. A normal message goes after that
    // answer, even when submitted during a locally initiated Codex task.
    private function running(?int $guideAt): ?string
    {
        if (!$this->steering || $this->intent || $this->uncertain) {
            return null;
        }
        $root = $this->log->running($guideAt ?? (time()+1));
        $head = $this->pending[0]['turn'] ?? null;
        if (!$root || ($head && !$head->acceptsGuidance($root) && !$head->waitingAfter($root))) {
            return null;
        }
        // Never allow guidance to overtake a previously queued message.
        return $guideAt && ($head?->superseded() || $this->queue()) ? null : $root;
    }

    public function reported(array $milestones): void
    {
        if (isset($milestones['withheld_message'])) unset($this->withheld[$milestones['withheld_message']]);
    }

    // Never infer an individual receipt from the activity of the session.
    public function milestones(): array
    {
        if ($this->uncertain) return [];
        $result = [];
        foreach ($this->withheld as $message => $until) {
            if ($until < time()) unset($this->withheld[$message]);
            else {
                $result['withheld_message'] = $message;
                break;
            }
        }
        foreach (array_slice($this->pending, 0, 32) as $entry) {
            $turn = $entry['turn'];
            if ($turn->complete() || $turn->superseded()) continue;
            if ($turn->received()) {
                $result['started_message'] ??= $turn->message;
            } elseif ($entry['queued']) {
                $result['queued_messages'][] = $turn->message;
            }
        }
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

    public function ready(?string $delivery = null, ?int $guideAt = null): bool
    {
        if ($delivery !== null && isset($this->unsupported[$delivery])) {
            return false;
        }
        $this->log->verify();
        if ($this->uncertain || $this->intent || $this->session->pane !== $this->log->editor->target || !$this->session->active()) {
            return false;
        }
        // Do not scan the idle transcript window on every busy queue check.
        $root = $this->running($guideAt);
        if (!$root && !$this->pending && $this->log->idle()) {
            return $this->log->editor->matches();
        }
        if ($delivery === null || $root === null) return false;
        $queue = $this->queue();
        if (!$this->log->editor->matches(null, true, $queue)) return false;
        // A narrow or changing frame can recover before the turn ends.
        // Recheck the size without fetching a second copy of any attachment.
        return !$this->crowded || $this->crowded[0] !== $delivery || $this->crowded[1] !== $root
            || $this->log->editor->room($this->crowded[2], $queue);
    }

    public function submitIfIdle(SubmissionRequest $request): Submission
    {
        if ($request->guideAt && !$this->steering) {
            return Submission::Deferred;
        }
        $from = count($this->files);
        try {
            return $result = $this->submitGuarded($request, $from);
        } finally {
            if (($result ?? null) === Submission::Deferred) {
                $this->clearImages($from);
            }
        }
    }

    private function submitGuarded(SubmissionRequest $request, int $from): Submission
    {
        if ($request->images) {
            $request = $this->download($request);
            if (!$request) {
                return Submission::Deferred;
            }
        }
        $literal = $this->log->editor->literal($request);
        if ($literal === null) {
            // Unsupported immutable content stays pending without a dispatch loop.
            if (count($this->unsupported) >= 1024) {
                array_shift($this->unsupported);
            }
            $this->unsupported[$request->delivery] = true;
            return Submission::Deferred;
        }
        if (!$this->ready($request->delivery, $request->guideAt)) {
            return Submission::Deferred;
        }
        $running = $this->running($request->guideAt);
        if ($this->pending && !$running) {
            return Submission::Deferred;
        }
        $followUp = $running && !$request->guideAt;
        $queue = $this->queue();
        $intro = !$this->introduced ? $this->log->editor->literal($request, true) : $literal;
        $introduce = $intro !== $literal && (!$running || $this->log->editor->room(mb_strwidth($intro), $queue));
        if ($introduce) $literal = $intro;
        if ($running && !$this->log->editor->room(mb_strwidth($literal), $queue)) {
            // Do not download the same images repeatedly while the queue is full.
            $this->crowded = [$request->delivery, $running, mb_strwidth($literal)];
            return Submission::Deferred;
        }
        $this->uncertain = true;
        $cursor = $this->log->position();
        $turn = $followUp ? $this->log->followUp($request, $literal, $this->pending ? null : $running)
            : $this->log->begin($request, $literal, $running);
        $result = $this->log->editor->submit($this->session, $request, $this->log, $running, $queue, $introduce);
        if ($result === Submission::Deferred) {
            $this->log->resume($cursor);
            $this->uncertain = false;
            return $result;
        }
        if ($result === Submission::Transmitted) {
            $files = count($this->files) - $from;
            if (!$followUp && $this->pending) {
                // A guide replaces the active reply target. Keep its images.
                $files += array_shift($this->pending)['files'];
            }
            $this->pending[] = ['turn' => $turn, 'files' => $files, 'queued' => (bool)$followUp];
            $limit = hrtime(true) + 3_000_000_000;
            do {
                // The queue can drain before the first frame is captured.
                // Read in order, preserving earlier answers until confirmed.
                foreach ($this->pending as $entry) {
                    if (!$entry['turn']->complete()) {
                        // A long local task leaves more than one read window
                        // before the first queued receipt. Catch up in order so
                        // a drain is never judged from a stale cursor.
                        do {
                            $before = $this->log->position();
                            $this->log->read($entry['turn']);
                        } while (!$entry['turn']->complete() && $this->log->position() > $before
                            && hrtime(true) < $limit);
                        if (!$entry['turn']->complete()) {
                            break;
                        }
                    }
                }
                $confirmed = $turn->received();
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
                    if ($introduce) $this->introduced = true;
                    $this->uncertain = false;
                    return Submission::Transmitted;
                }
                usleep(50000);
            } while (hrtime(true) < $limit);
        }
        return Submission::Unknown;
    }

    /** Call only after a successful host acknowledgement. Reuse an unconfirmed intent. */
    public function relay(callable $send): bool
    {
        if ($this->uncertain || !$this->session->active()) {
            throw new RuntimeException('Session requires local review.');
        }
        $this->log->verify();
        $turn = $this->pending[0]['turn'] ?? null;
        if (!$turn) {
            return false;
        }
        $this->uncertain = true;
        $this->log->read($turn);
        $this->uncertain = false;
        if (!$turn->complete()) {
            return false;
        }
        if ($turn->superseded()) {
            // The final answer now has a different audience. Send only the original reference.
            $this->withheld[$turn->message] = time() + 60;
        } else {
            $this->intent ??= ['request_id' => (string) Uuid::v4(),
                'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 300),
                'input' => ['in_reply_to' => $turn->message,
                    'content' => ['type' => 'text', 'version' => 1, 'text' => $turn->answer()]]];
            $send($this->intent);
            $this->intent = null;
        }
        $count = array_shift($this->pending)['files'];
        foreach (array_splice($this->files, 0, $count) as $file) {
            @unlink($file);
        }
        return !$turn->superseded();
    }
}
