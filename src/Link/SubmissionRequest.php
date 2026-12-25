<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

use Sowapps\SoHub\Protocol\Contract;
use Sowapps\SoHub\Protocol\Operation;

final readonly class SubmissionRequest
{
    private function __construct(
        public string $delivery,
        public int $revision,
        public string $attempt,
        public string $message,
        public string $contact,
        public string $instance,
        public string $channel,
        public string $text,
        public int $deadline,
        public array $images = [],
        public ?int $guideAt = null,
        public ?string $parent = null,
        public ?string $excerpt = null,
    ) {}

    public function withPaths(array $paths): self
    {
        return new self($this->delivery, $this->revision, $this->attempt, $this->message, $this->contact,
            $this->instance, $this->channel, $this->text."\nAttached images:\n".implode("\n", $paths), $this->deadline, [],
            $this->guideAt, $this->parent, $this->excerpt);
    }

    /** A text the terminal line cannot carry travels as a private file, like an image. */
    public function withTextFile(string $path): self
    {
        return new self($this->delivery, $this->revision, $this->attempt, $this->message, $this->contact,
            $this->instance, $this->channel, "Full message from the phone, read it entirely in this file:\n".$path, $this->deadline, [],
            $this->guideAt, $this->parent, $this->excerpt);
    }

    // Called only on an authenticated response to the original dispatch.
    public static function fromDispatch(array $payload, string $requestId, ?int $guideAt = null): ?self
    {
        Contract::received(Operation::Dispatch, $payload);
        $result = (object) $payload['result'];
        if ($payload['request_id'] !== $requestId || isset($result->state) || !isset($result->content)) {
            return null;
        }
        $content = (object) $result->content;
        Contract::text($content->text);
        // A person can force a message between the poll and this response. It is then guidance from now.
        $guideAt = isset($content->timing) ? $guideAt ?? time() : null;
        $reference = (object) ($result->reply_context ?? []);
        if (isset($reference->excerpt)) {
            Contract::text($reference->excerpt);
            if (preg_match('/[\p{C}\p{Zl}\p{Zp}]/u', $reference->excerpt)) {
                return null;
            }
        }
        return new self(
            $result->id, $result->revision, $result->attempt_id, $result->message_id,
            $result->contact_point_id, $result->instance, $result->channel, $content->text,
            strtotime($result->submit_before), $content->images ?? [], $guideAt, $reference->id ?? null, $reference->excerpt ?? null,
        );
    }
}
