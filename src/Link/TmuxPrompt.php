<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

use RuntimeException;
use Symfony\Component\Uid\Uuid;

final class TmuxPrompt implements GuardedPrompt
{
    private ?ClientTurn $turn = null;
    private ?array $intent = null;
    private bool $uncertain = false;
    private array $unsupported = [];

    private array $files = [];

    public function __construct(private readonly TmuxSession $session, private readonly NativeTranscript $log,
        private readonly ?HttpsDeliveryTransport $images = null,
        private readonly bool $steering = false, ?ClientTurn $recovered = null)
    {
        $this->turn = $recovered;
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

    private function guiding(?int $accepted): ?string
    {
        if (!$this->steering || !$accepted || $this->uncertain || $this->intent) {
            return null;
        }
        $running = $this->log->running($accepted);
        return $running && (!$this->turn || $this->turn->acceptsGuidance($running)) ? $running : null;
    }

    public function ready(?string $delivery = null, ?int $guideAt = null): bool
    {
        if ($delivery !== null && isset($this->unsupported[$delivery])) {
            return false;
        }
        $this->log->verify();
        if ($this->uncertain || $this->session->pane !== $this->log->editor->target || !$this->session->active()) {
            return false;
        }
        return $this->guiding($guideAt) !== null ? $this->log->editor->matches(null, true)
            : !$this->turn && $this->log->idle() && $this->log->editor->matches();
    }

    public function submitIfIdle(SubmissionRequest $request): Submission
    {
        if ($request->guideAt && !$this->steering) {
            return Submission::Deferred;
        }
        $from = count($this->files);
        try {
            return $result = $this->submitGuarded($request);
        } finally {
            if (($result ?? null) === Submission::Deferred) {
                $this->clearImages($from);
            }
        }
    }

    private function submitGuarded(SubmissionRequest $request): Submission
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
        $running = $this->guiding($request->guideAt);
        if ($this->turn && !$running) {
            return Submission::Deferred;
        }
        $this->uncertain = true;
        $cursor = $this->log->position();
        $turn = $this->log->begin($request, $literal, $running);
        $result = $this->log->editor->submit($this->session, $request, $this->log, $running);
        if ($result === Submission::Deferred) {
            // A prior remote turn may have finished during the final editor checks.
            $this->log->resume($cursor);
            $this->uncertain = false;
            return $result;
        }
        if ($result === Submission::Transmitted) {
            // A busy client can append its receipt after rendering the next frame.
            // Wait for the same turn only. Never retry a submission on a timeout.
            $limit = hrtime(true) + 3_000_000_000;
            do {
                $this->log->read($turn);
                if ($turn->received() || ($running && $this->log->editor->queued($literal)
                    && $running === $this->log->running($request->guideAt))) {
                    $this->turn = $turn;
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
        if (!$this->turn) {
            return false;
        }
        $this->uncertain = true;
        if (!$this->turn->superseded()) {
            $this->log->read($this->turn);
        }
        if ($this->turn->superseded() && $this->log->idle()) {
            $this->clearImages();
            $this->turn = null;
            $this->uncertain = false;
            return false;
        }
        $this->uncertain = false;
        $answer = $this->turn->answer();
        if ($answer === null) {
            return false;
        }
        $this->intent ??= ['request_id' => (string) Uuid::v4(),
            'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 300),
            'input' => ['in_reply_to' => $this->turn->message,
                'content' => ['type' => 'text', 'version' => 1, 'text' => $answer]]];
        $send($this->intent);
        $this->clearImages();
        $this->intent = $this->turn = null;
        return true;
    }
}
