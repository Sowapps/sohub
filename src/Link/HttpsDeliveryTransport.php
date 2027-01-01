<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

use InvalidArgumentException;
use Sowapps\SoHub\Protocol\CaptureClaim;
use Sowapps\SoHub\Protocol\Contract;
use Sowapps\SoHub\Protocol\Json;
use Sowapps\SoHub\Protocol\Operation;
use Symfony\Component\Uid\Uuid;

// The local installation supplies one trusted origin and a host credential.
// Delivery metadata and message text can never select a URL or header.
final class HttpsDeliveryTransport implements DeliveryTransport, OriginalImageTransport, CancelChannel, DraftChannel, PermissionChannel
{
    private readonly HttpsEndpoint $endpoint;
    private int $idle = 1;
    private ?CaptureClaim $capture = null;
    private int $pollStarted = 0;
    private ?string $binding = null;
    private ?CaptureAvailability $images = null;
    private ?string $control = null;
    private ?string $contact = null;
    private ?string $link = null;
    private ?array $draft = null;
    private ?array $cancel = null;
    private bool $resume = false;
    private ?ContextTarget $contextTarget = null;

    public function enableCancellation(HostSession $session, string $client, bool $automatic, bool $resume = false,
        ?ContextTarget $contextTarget = null): void
    {
        if (!preg_match('/^[a-z][a-z0-9_-]{0,31}$/D', $client)) throw new InvalidArgumentException();
        $this->control = $session->contact.'/'.$session->instance.'/%s/'.$client.'/'.(int) $automatic;
        $this->contact = $session->contact;
        $this->resume = $resume;
        $this->contextTarget = $contextTarget;
        $this->link = (string) Uuid::v4();
    }

    public function handleDraft(DraftTarget $target): bool
    {
        $request = $this->draft;
        $this->draft = null;
        if (!$request || $request['link']!==$this->link) return false;
        try {
            $result = $target->handleDraft($request['ticket'],$request['preview'],$request['until']);
            $body = json_encode(['link'=>$this->link]+$result, JSON_THROW_ON_ERROR);
            $this->endpoint->request('/api/v1/terminal-draft/'.$request['ticket'], $body, ['Accept: application/json']);
        } catch (\Throwable) {
            // No replay on a lost response. In particular, never repeat a cut.
            fwrite(STDERR,"Editor request unconfirmed.\n");
        }
        return true;
    }

    public function takeCancel(): ?array
    {
        $request = $this->cancel;
        $this->cancel = null;
        return $request && $request['link'] === $this->link ? $request : null;
    }

    public function confirmAutomatic(string $delivery): bool
    {
        if (!$this->link || strlen($delivery) !== 36 || !Uuid::isValid($delivery)) return false;
        $body = json_encode(['link'=>$this->link], JSON_THROW_ON_ERROR);
        $reply = $this->endpoint->request('/api/v1/terminal-cancel/automatic/'.$delivery, $body, ['Accept: application/json']);
        return json_decode($reply, true, 4, JSON_THROW_ON_ERROR) === ['ok'=>true];
    }

    public function reportCancel(string $ticket, string $state): void
    {
        if (!$this->link || strlen($ticket) !== 36 || !Uuid::isValid($ticket)) throw new InvalidArgumentException();
        $body = json_encode(['link'=>$this->link, 'state'=>$state], JSON_THROW_ON_ERROR);
        $this->endpoint->request('/api/v1/terminal-cancel/'.$ticket, $body, ['Accept: application/json']);
    }

    public function pollPermission(?array $prompt): ?array
    {
        if (!$this->link || !$this->contact || strlen($this->contact) !== 36 || !Uuid::isValid($this->contact)) {
            throw new InvalidArgumentException();
        }
        $body = json_encode(['link'=>$this->link, 'prompt'=>$prompt], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $reply = Json::object($this->endpoint->request('/api/v1/terminal-permission/'.$this->contact, $body,
            ['Accept: application/json']));
        if ((array)$reply === ['decision'=>null]) return null;
        if ($prompt === null || count((array)$reply) !== 1 || !($reply->decision ?? null) instanceof \stdClass) {
            throw new \UnexpectedValueException('Invalid permission response.');
        }
        return (array)$reply->decision;
    }

    public function reportPermission(string $ticket, string $state): void
    {
        if (!$this->link || strlen($ticket) !== 36 || !Uuid::isValid($ticket)) throw new InvalidArgumentException();
        $observed = PermissionMenu::tryFrom($state);
        if (!$observed && !in_array($state, ['answered','failed','unknown'], true)) throw new InvalidArgumentException();
        $body = json_encode(['link'=>$this->link] + ($observed
            ? ['state'=>'unknown','observation'=>$observed->value] : ['state'=>$state]), JSON_THROW_ON_ERROR);
        $reply = Json::object($this->endpoint->request('/api/v1/terminal-permission/result/'.$ticket, $body,
            ['Accept: application/json']));
        if ((array)$reply !== ['ok'=>true]) throw new \UnexpectedValueException();
    }

    public function enableImagesOf(HostSession $session, CaptureAvailability $images): void
    {
        $this->binding = $session->contact.'/'.$session->instance;
        $this->images = $images;
    }

    /** Keep render work off the delivery path and verify the binding on both sides of the render. */
    public function tickCapture(NativeTranscript $log, HostSession $session): bool
    {
        if (!$this->images || $this->binding !== $session->contact.'/'.$session->instance || !$session->active()) return false;
        $claim = $this->capture;
        $this->capture = null;
        $now = intdiv(hrtime(true),1_000_000_000);
        try {
            $frame = $this->images->refreshCaptureAvailability($now);
            if ($frame && $session->active()) {
                [$key,$png] = $frame;
                $log->verify();
                if ($log->editor->readable()) {
                    $this->endpoint->request('/api/v1/terminal-image/'.$key, $png, ['Accept: application/json'], png: true);
                }
            }
            if ($claim && $this->images->available() && !$this->images->rendering()) {
                $automatic = str_starts_with($claim->ticket,'auto/');
                $grid = PaneImage::grid($log,$automatic);
                if ($grid !== null) $this->images->request($claim,$grid,$now,$this->pollStarted);
            }
        } catch (\Throwable) {
            // Do not retry a claimed ticket or put the terminal output in a log.
            fwrite(STDERR,"Terminal image unavailable.\n");
        }
        return $this->images->rendering();
    }

    public function idleSeconds(): int
    {
        return $this->idle;
    }

    public function __construct(string $origin, #[\SensitiveParameter] string $credential, bool $forge = false)
    {
        $this->endpoint = new HttpsEndpoint($origin, $credential, $forge);
    }

    public function image(string $id, string $attempt): array
    {
        return $this->fetchImage($id, $attempt, null);
    }

    public function originalImage(string $image, string $attempt, string $message): array
    {
        return $this->fetchImage($image, $attempt, $message);
    }

    private function fetchImage(string $id, string $attempt, ?string $message): array
    {
        foreach ([$id, $attempt, ...($message === null ? [] : [$message])] as $value) {
            if (!\Symfony\Component\Uid\Uuid::isValid($value) || strlen($value) !== 36) {
                throw new InvalidArgumentException('Invalid attachment reference.');
            }
        }
        $path = '/api/v1/images/'.$id;
        $headers = ['X-SoHub-Attempt: '.$attempt];
        if ($message !== null) $headers[] = 'X-SoHub-Original: '.$message;
        $meta = json_decode($this->endpoint->request($path, null, $headers), true, 4, JSON_THROW_ON_ERROR);
        if (!preg_match('/^[0-9]{10}\.[a-f0-9]{64}$/D', $meta['ticket'] ?? '')) {
            throw new \RuntimeException('Invalid image ticket.');
        }
        $bytes = $this->endpoint->request($path.'?ticket='.$meta['ticket'], null, $headers, true);
        $info = @getimagesizefromstring($bytes);
        if (!$info || $info['mime'] !== $meta['type'] || !hash_equals(hash('sha256', $bytes), $meta['digest'])) {
            throw new \RuntimeException('Image validation failed.');
        }
        return [match ($info[2]) {
            IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_WEBP => 'webp',
        }, $bytes];
    }

    public function exchange(Operation $operation, array $parameters): string
    {
        if (!$operation->hostOnly()) {
            throw new InvalidArgumentException('Expected a host operation.');
        }
        $input = json_encode((object) $parameters, JSON_THROW_ON_ERROR);
        Contract::input($operation, Json::object($input));
        $path = $operation->path();
        if (!$operation->writes() && $parameters) {
            $path .= '?'.http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
        }
        $headers = ['Accept: application/json'];
        $announce = $operation === Operation::Poll && $this->images?->available() && !$this->images->rendering();
        if ($announce) $headers[]='SoHub-Capture: '.$this->binding;
        $poll = $operation === Operation::Poll && $this->control;
        if ($poll) {
            $this->cancel = null;
            $this->draft = null;
            $headers[] = 'SoHub-Draft: 1';
            if ($this->resume) $headers[] = 'SoHub-Resume: 1';
            $sample = $this->contextTarget?->contextSample();
            if ($sample) $headers[] = 'SoHub-Context: '.$sample['used'].'/'.(int)$sample['ready'];
            $headers[] = 'SoHub-Cancel: '.sprintf($this->control, $this->link);
            $until = hrtime(true) + 2_000_000_000;
        }
        try {
            $started = hrtime(true);
            $raw = $this->endpoint->request($path, $operation->writes() ? $input : null, $headers,
                idle: $idle, capture: $ticket, cancel: $action, draft: $draft, responseHeaders: $response);
        } catch (\Throwable $error) {
            // A discovery retry after a broken connection must not inherit a queued press.
            if ($this->control) $this->link = (string) Uuid::v4();
            throw $error;
        }
        if ($poll && !$action && $draft && $draft['link']===$this->link) {
            $this->draft = $draft + ['until'=>$until];
        }
        if ($poll && $action && $action['link'] === $this->link && ($action['action'] !== 'resume' || $this->resume)
            && ($action['action'] !== 'compact' || ($sample['ready'] ?? false))) {
            $this->cancel = $action + ['until'=>$until];
        }
        if ($announce && $ticket) {
            $this->capture = CaptureClaim::fromHeaders($ticket,$response);
            $this->pollStarted = $started;
        }
        if ($operation === Operation::Poll) $this->idle = $idle;
        return $raw;
    }
}
