<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

use InvalidArgumentException;
use Sowapps\SoHub\Protocol\Contract;
use Sowapps\SoHub\Protocol\Json;
use Sowapps\SoHub\Protocol\Operation;

// The local installation supplies one trusted origin and a host credential.
// Delivery metadata and message text can never select a URL or header.
final class HttpsDeliveryTransport implements DeliveryTransport, ImageTransport
{
    private readonly HttpsEndpoint $endpoint;
    private int $idle = 1;
    private ?string $capture = null;
    private ?string $binding = null;

    public function enableImagesOf(TmuxSession $session): void
    {
        $this->binding = $session->contact.'/'.$session->instance;
    }

    /** A capture failure is independent of the delivery currently being polled. */
    public function capture(NativeTranscript $log, TmuxSession $session): void
    {
        $ticket = $this->capture;
        $this->capture = null;
        if (!$ticket || $this->binding !== $session->contact.'/'.$session->instance || !$session->active()) return;
        try {
            $png = PaneImage::snapshot($log);
            if ($png && $session->active()) {
                $this->endpoint->request('/api/v1/terminal-image/'.$ticket, $png, ['Accept: application/json'], png: true);
            }
        } catch (\Throwable) {
            fwrite(STDERR,"Terminal image unavailable.\n");
        }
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
        foreach ([$id, $attempt] as $value) {
            if (!\Symfony\Component\Uid\Uuid::isValid($value) || strlen($value) !== 36) {
                throw new InvalidArgumentException('Invalid attachment reference.');
            }
        }
        $path = '/api/v1/images/'.$id;
        $headers = ['X-SoHub-Attempt: '.$attempt];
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
        if ($operation === Operation::Poll && $this->binding) $headers[]='SoHub-Capture: '.$this->binding;
        $raw = $this->endpoint->request($path, $operation->writes() ? $input : null, $headers, idle: $idle, capture: $ticket);
        if ($operation === Operation::Poll && $this->binding) $this->capture = $ticket;
        if ($operation === Operation::Poll) $this->idle = $idle;
        return $raw;
    }
}
