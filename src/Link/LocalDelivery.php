<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

use RuntimeException;

// Host-local records never contain message bodies, credentials or terminal
// coordinates. Keep the directory private and durable across restarts.
final readonly class LocalDelivery
{
    public function __construct(
        private string $directory,
        private string $contact,
        private string $instance,
        private ?GuardedPrompt $prompt,
    ) {
        if (!is_dir($directory) || is_link($directory) || (fileperms($directory) & 077) !== 0) {
            throw new RuntimeException('A private delivery directory is required.');
        }
    }

    public function submit(SubmissionRequest $request): Submission
    {
        if ($request->contact !== $this->contact || $request->instance !== $this->instance) {
            return Submission::Deferred;
        }
        $file = fopen($this->directory.'/'.$request->delivery, 'c+b');
        if (!$file) {
            throw new RuntimeException('Cannot open delivery record.');
        }
        try {
            if (!flock($file, LOCK_EX | LOCK_NB)) {
                return Submission::Unknown;
            }
            $size = fstat($file)['size'];
            if ($size > 0) {
                // A torn final record cannot be treated as a clean deferral.
                if (fseek($file, max(0, $size - 1024)) !== 0) {
                    return Submission::Unknown;
                }
                $tail = stream_get_contents($file);
                if (!$tail || !str_ends_with($tail, "\n")) {
                    return Submission::Unknown;
                }
                $lines = explode("\n", rtrim($tail, "\n"));
                $saved = json_decode(end($lines), true);
                if (!is_array($saved) || !is_string($saved['attempt'] ?? null)
                    || !is_int($saved['revision'] ?? null) || !is_string($saved['state'] ?? null)) {
                    return Submission::Unknown;
                }
                if ($saved['attempt'] === $request->attempt) {
                    return Submission::tryFrom($saved['state']) ?? Submission::Unknown;
                }
                if ($saved['state'] !== Submission::Deferred->value || $request->revision <= $saved['revision']) {
                    return Submission::Unknown;
                }
            }
            if ($request->deadline <= time() || $this->prompt === null) {
                $this->record($file, $request, Submission::Deferred);
                return Submission::Deferred;
            }
            // Until a conclusive outcome is durably saved, a crash here
            // prohibits any automatic repeat, even for a new attempt.
            $this->record($file, $request, Submission::Unknown);
            try {
                $outcome = $this->prompt->submitIfIdle($request);
            } catch (\Throwable) {
                return Submission::Unknown;
            }
            $this->record($file, $request, $outcome);
            return $outcome;
        } finally {
            fclose($file);
        }
    }

    private function record($file, SubmissionRequest $request, Submission $outcome): void
    {
        $json = json_encode([
            'revision' => $request->revision, 'attempt' => $request->attempt, 'state' => $outcome->value,
        ], JSON_THROW_ON_ERROR)."\n";
        if (fseek($file, 0, SEEK_END) !== 0 || fwrite($file, $json) !== strlen($json) || !fsync($file)) {
            throw new RuntimeException('Cannot persist delivery record.');
        }
        // Persist the directory entry too before attempting any external effect.
        $directory = fopen($this->directory, 'r');
        if (!$directory || !fsync($directory)) {
            throw new RuntimeException('Cannot persist delivery directory.');
        }
        fclose($directory);
    }
}
