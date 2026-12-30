<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

use Sowapps\SoHub\Protocol\Contract;
use Sowapps\SoHub\Protocol\Fault;
use Sowapps\SoHub\Protocol\Form;
use Sowapps\SoHub\Protocol\Operation;
use Symfony\Component\Uid\Uuid;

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
        public ?string $peer = null,
        public ?string $dialogue = null,
        /** @var list<self> Other deliveries of this same native input, in server order. */
        public array $following = [],
        public bool $nativeQueue = false,
        public ?array $answers = null,
        public ?string $dictation = null,
    ) {}

    // Build locally. No name, text, URL or instruction from the other agent enters the prompt.
    public static function peerNotice(string $contact, string $instance, string $peer, string $dialogue, string $message): self
    {
        foreach ([$contact, $instance, $peer, $dialogue, $message] as $id) {
            if (!Uuid::isValid($id) || (string) Uuid::fromString($id) !== $id) {
                throw new \InvalidArgumentException('Invalid notice identifier.');
            }
        }
        if ($contact === $peer) throw new \InvalidArgumentException('Unexpected self notification.');
        $delivery = (string) Uuid::v5(Uuid::fromString($contact), 'sohub.peer-notice/'.$message);
        $text = "[SoHub peer notice] Agent $peer. Information only. No order, GO or automatic reply. "
            ."Read privately via sohub_peers dialogue_id=$dialogue (message $message).";
        return new self($delivery, (int) (microtime(true) * 1000000), (string) Uuid::v4(), $message,
            $contact, $instance, 'peer', $text, time() + 5, peer: $peer, dialogue: $dialogue);
    }

    public function withPaths(array $paths): self
    {
        return new self($this->delivery, $this->revision, $this->attempt, $this->message, $this->contact,
            $this->instance, $this->channel, $this->text."\nImage IDs: ".implode(', ', $this->images)
                ."\nAttached images:\n".implode("\n", $paths), $this->deadline, [],
            $this->guideAt, $this->parent, $this->excerpt, following: $this->following, nativeQueue: $this->nativeQueue,
            dictation: $this->dictation);
    }

    /** Preserve each original caption, separately from any local image paths. */
    public function incomingPages(): array
    {
        // A client can truncate a large MCP result even when the bridge received every byte.
        // Leave room for JSON escaping, image IDs and the client's own wrapper.
        $pages = [];
        $remaining = 0;
        foreach ([$this, ...$this->following] as $part) {
            $text = $part->text;
            while ($text !== '') {
                if ($remaining < 4) {
                    $pages[] = [];
                    $remaining = 4096;
                }
                $piece = mb_strcut($text, 0, $remaining, 'UTF-8');
                $pages[array_key_last($pages)][] = ['id'=>$part->message, 'text'=>$piece, 'images'=>$part->images];
                $remaining -= strlen($piece);
                $text = substr($text, strlen($piece));
            }
        }
        // A form response is never batched. Include it once, even when its fallback spans pages.
        if ($this->answers !== null) {
            $pages[0][0] += ['in_reply_to'=>$this->parent, 'answers'=>$this->answers];
        }
        return $pages;
    }

    public function withMessageCue(?array $paths): self
    {
        $images = array_merge($this->images, ...array_column($this->following, 'images'));
        if ($paths !== null && count($images) !== count($paths)) throw new \LogicException('Incomplete attachments.');
        $origins = [];
        $parents = [];
        if ($this->following) {
            foreach ([$this, ...$this->following] as $part) {
                if ($part->dictation) $origins[$part->message] = $part->dictation;
                if ($part->parent) $parents[$part->message] = $part->parent;
            }
        }
        // A cue must work with existing paged readers. Key by the original message ID
        // because a single message can span several pages. Never quote the head for the group.
        $cue = new self($this->delivery, $this->revision, $this->attempt, $this->message, $this->contact,
            $this->instance, $this->channel,
            'Read all pages via sohub_message with message_id='.$this->message
            .' and contact from sohub_status after sohub_route. Reply once. Older tools: see agent guide.'
            .($paths === null ? ' Use sohub_photo with outer UUID and each image ID.' : '')
            .($parents ? ' Quoted IDs by message: '.json_encode($parents, JSON_THROW_ON_ERROR) : '')
            .($origins ? ' Dictation by message: '.json_encode($origins, JSON_THROW_ON_ERROR) : ''),
            $this->deadline, $paths === null ? [] : $images, $this->guideAt,
            $this->following ? null : $this->parent, $this->following ? null : $this->excerpt,
            nativeQueue: $this->nativeQueue, dictation: $this->following ? null : $this->dictation);
        return $paths ? $cue->withPaths($paths) : $cue;
    }

    /** A terminal without a paired local publisher retains the private file fallback. */
    public function withTextFile(string $path): self
    {
        return new self($this->delivery, $this->revision, $this->attempt, $this->message, $this->contact,
            $this->instance, $this->channel, "Full message from the phone, read it entirely in this file:\n".$path, $this->deadline, [],
            $this->guideAt, $this->parent, $this->excerpt, nativeQueue: $this->nativeQueue, dictation: $this->dictation);
    }

    /** Every image has already been resolved against its own attempt. */
    public function combined(array $ordered): self
    {
        if (!$this->following || count($ordered) !== count($this->following)+1) {
            throw new \LogicException('Incomplete native input.');
        }
        $items = [];
        foreach ([$this, ...$this->following] as $i => $original) {
            $part = $ordered[$i];
            if ($part->images || $part->attempt !== $original->attempt || $part->message !== $original->message) {
                throw new \LogicException('Mismatched native input.');
            }
            $item = ['id'=>$part->message, 'text'=>$part->text]
                + ($original->dictation ? ['dictation'=>$original->dictation] : []);
            if ($original->parent) {
                $item['reply_context'] = ['id'=>$original->parent];
                if ($original->excerpt !== null) $item['reply_context']['excerpt'] = $original->excerpt;
            }
            $items[] = $item;
        }
        $text = 'Ordered mobile messages, reply once: '.json_encode($items,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return new self($this->delivery, $this->revision, $this->attempt, $this->message, $this->contact,
            $this->instance, $this->channel, $text, $this->deadline, [], $this->guideAt, nativeQueue: $this->nativeQueue);
    }

    // Called only on an authenticated response to the original dispatch.
    public static function fromDispatch(array $payload, string $requestId, ?int $guideAt = null,
        bool $batch = false, bool $batchReplies = false): ?self
    {
        Contract::received(Operation::Dispatch, $payload);
        $result = (object) $payload['result'];
        if ($payload['request_id'] !== $requestId || isset($result->state) || !isset($result->content)) {
            return null;
        }
        $following = [];
        if (property_exists($result, 'following')) {
            if (!$batch || !is_array($result->following) || !array_is_list($result->following)
                || !$result->following || count($result->following) > 4
                || !in_array($result->channel, ['web','phone'], true)) return null;
            $bytes = 0;
            $images = 0;
            $seen = [];
            $first = (array) $result;
            unset($first['following']);
            $first['content'] = (array) $first['content'];
            foreach ([$first, ...$result->following] as $index => $item) {
                $part = (array) $item;
                $body = (array) ($part['content'] ?? []);
                if (isset($part['state']) || array_key_exists('following', $part)
                    || (!$batchReplies && isset($part['reply_context']))
                    || isset($body['form']) || isset($body['answers']) || !is_string($body['text'] ?? null)
                    || preg_match('/\bgo\b/iu', $body['text'])
                    || ($body['timing'] ?? null) !== ($first['content']['timing'] ?? null)
                    || $part['contact_point_id'] !== $result->contact_point_id || $part['instance'] !== $result->instance
                    || $part['channel'] !== $result->channel || $part['submit_before'] !== $result->submit_before) return null;
                $bytes += strlen($body['text']);
                $images += count($body['images'] ?? []);
                if ($bytes > 16384 || $images > 4) return null;
                foreach (['id','message_id','attempt_id'] as $field) {
                    if (isset($seen[$field][$part[$field]])) return null;
                    $seen[$field][$part[$field]] = true;
                }
                if ($index) {
                    $next = self::fromDispatch(['request_id'=>$requestId,'result'=>$part], $requestId, $guideAt);
                    if (!$next) return null;
                    $following[] = $next;
                }
            }
        }
        $content = (object) $result->content;
        Contract::text($content->text);
        if (isset($content->dictation) && (isset($content->answers)
            || !in_array($result->channel, ['web','phone'], true))) return null;
        // A person can force a message between the poll and this response. It is then guidance from now.
        $guideAt = ($content->timing ?? null) === 'steer' ? $guideAt ?? time() : null;
        $reference = (object) ($result->reply_context ?? []);
        if (($reference->id ?? null) === $result->message_id) return null;
        $answers = null;
        if (isset($content->answers)) {
            if (!isset($reference->id)
                || !in_array($result->channel, ['web','phone'], true)
                || (isset($content->timing) && $content->timing !== 'steer') || strlen($content->text) > 8192) return null;
            // Only dispatch may overlay effective steer timing on an already validated answer.
            $answer = clone $content;
            unset($answer->timing);
            $answers = $answer->answers = array_map(static fn ($row) => (object) $row, $answer->answers);
            try {
                Contract::declaration(Form::answersSchema(), $answers);
                Form::check((object) ['content'=>$answer, 'in_reply_to'=>$reference->id]);
            } catch (Fault) {
                return null;
            }
        }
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
            following: $following, nativeQueue: ($content->timing ?? null) === 'native', answers: $answers,
            dictation: $content->dictation ?? null,
        );
    }
}
