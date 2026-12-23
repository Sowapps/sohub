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
        private readonly ?HttpsDeliveryTransport $images = null) {}

    private function clearImages(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
        $this->files = [];
    }

    public function __destruct()
    {
        $this->clearImages();
    }

    private function download(SubmissionRequest $request): ?SubmissionRequest
    {
        if (!$this->images || !$this->ready($request->delivery)) {
            return null;
        }
        $this->clearImages();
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
            return $request->withPaths($this->files);
        } catch (\Throwable) {
            return null;
        } finally {
            umask($mask);
        }
    }

    public function ready(?string $delivery = null): bool
    {
        if ($delivery !== null && isset($this->unsupported[$delivery])) {
            return false;
        }
        $this->log->verify();
        return !$this->turn && !$this->uncertain && $this->session->pane === $this->log->editor->target
            && $this->session->active() && $this->log->idle() && $this->log->editor->matches();
    }

    public function submitIfIdle(SubmissionRequest $request): Submission
    {
        if ($request->images) {
            $request = $this->download($request);
            if (!$request) {
                $this->clearImages();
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
        if (!$this->ready($request->delivery)) {
            return Submission::Deferred;
        }
        $this->uncertain = true;
        $turn = $this->log->begin($request, $literal);
        $result = $this->log->editor->submit($this->session, $request, $this->log);
        if ($result === Submission::Deferred) {
            $this->uncertain = false;
            return $result;
        }
        if ($result === Submission::Transmitted) {
            // A busy client can append its receipt after rendering the next frame.
            // Wait for the same turn only. Never retry a submission on a timeout.
            $limit = hrtime(true) + 3_000_000_000;
            do {
                $this->log->read($turn);
                if ($turn->received()) {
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
        $this->log->read($this->turn);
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
