<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

use RuntimeException;
use Sowapps\SoHub\Protocol\{Contract, Json, Operation};
use Symfony\Component\Uid\Uuid;

/** A separate cursor and parser. Never change the position used for submission receipts. */
final class SessionFeed
{
    private const int WINDOW = 8388608;
    private const int LINE = 2097152;
    private int $offset = 0;
    private ?VisibleEvents $reader = null;
    private ?array $last = null;
    private ?array $pending = null;
    private int $next = 0;
    private int $heartbeat = 0;
    private ?string $profile = null;
    private readonly array $binding;

    public function __construct(private readonly DeliveryTransport $host, string $contact, string $instance,
        private readonly AgentClient $client, private readonly string $thread, private readonly mixed $stream,
        private readonly \Closure $verify)
    {
        $this->binding = ['contact_point_id'=>$contact, 'instance'=>$instance];
    }

    private function exchange(Operation $op, array $parameters): array
    {
        $raw = $this->host->exchange($op, $parameters);
        $payload = Json::object($raw);
        Contract::received($op, $payload);
        if ($payload->result->id !== $this->binding['contact_point_id']
            || $op->writes() && $payload->request_id !== $parameters['request_id']) {
            throw new RuntimeException('Unexpected synchronization response.');
        }
        return (array) $payload->result;
    }

    public function tick(int $idleSeconds = 1): void
    {
        if (time() < $this->next) {
            return;
        }
        $this->next = time() + min(12, 3 * $idleSeconds);
        $policy = $this->exchange(Operation::Observe, $this->binding);
        $continuous = $policy['mode'] === 'continuous';
        if ($policy['mode'] === 'explicit' || (!$continuous && isset($policy['checked_at']))) {
            $this->profile = $this->reader = $this->pending = $this->last = null;
            return;
        }
        $profile = $policy['mode'].'/'.$policy['detail'];
        if ($profile !== $this->profile || $this->pending && $policy['revision'] !== $this->pending['expected_revision']) {
            $this->reader = $this->pending = $this->last = null;
            $this->profile = $profile;
        }
        ($this->verify)();
        if (!$this->pending) {
            $size = fstat($this->stream)['size'];
            if ($size < $this->offset) {
                throw new RuntimeException('Transcript truncated.');
            }
            $snapshot = !$this->reader || !$continuous || $size - $this->offset > self::WINDOW;
            if ($snapshot) {
                $gap = $this->reader && $continuous;
                $this->reader = new VisibleEvents($this->client, $this->thread);
                $this->reader->gap = $gap;
                $this->offset = max(0, $size - self::WINDOW);
                $this->last = null;
                if ($this->offset > 0) {
                    fseek($this->stream, $this->offset);
                    fgets($this->stream, self::LINE + 1);
                    $this->offset = ftell($this->stream);
                }
            }
            $events = [];
            if (fseek($this->stream, $this->offset) !== 0) {
                throw new RuntimeException('Unreadable transcript.');
            }
            while ($this->offset < $size && count($events) < 4) {
                $line = fgets($this->stream, self::LINE + 1);
                if (!$line || !str_ends_with($line, "\n")) {
                    if ($line && strlen($line) >= self::LINE) {
                        $this->reader->gap = true;
                        do {
                            $line = fgets($this->stream, self::LINE + 1);
                        } while ($line && !str_ends_with($line, "\n") && ftell($this->stream) < $size);
                        $this->offset = ftell($this->stream);
                        continue;
                    }
                    break;
                }
                $row = json_decode($line, true, 64);
                if (!is_array($row)) {
                    $this->reader->gap = true;
                } else {
                    $entry = $this->reader->append($row, $this->offset, $policy['detail']);
                    if ($this->reader->relayed) {
                        $this->last = null;
                    }
                    if ($entry) {
                        $this->last = $entry;
                        if (!$snapshot) {
                            $events[] = $entry;
                        }
                    }
                }
                $this->offset = ftell($this->stream);
            }
            if (!$snapshot && !$events && isset($policy['checked_at']) && time() < $this->heartbeat) {
                return;
            }
            if ($snapshot || !$events && !isset($policy['checked_at'])) {
                $snapshot = true;
                $events = $this->last ? [$this->last] : [];
            }
            $this->pending = ['request_id' => (string) Uuid::v4(), 'expected_revision' => $policy['revision'],
                'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 120),
                'input' => $this->binding + ['events'=>$events, 'incomplete'=>$this->reader->gap, 'snapshot'=>$snapshot]];
        }
        ($this->verify)();
        if (strtotime($this->pending['expires_at']) <= time()) {
            $this->pending['request_id'] = (string) Uuid::v4();
            $this->pending['expires_at'] = gmdate('Y-m-d\TH:i:s\Z', time() + 120);
        }
        $this->exchange(Operation::Publish, $this->pending);
        $this->pending = null;
        $this->heartbeat = time() + 30;
    }
}
