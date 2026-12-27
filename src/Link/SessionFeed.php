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
    // Several screenshots can arrive between two reads. The window stays well above the longest line.
    private const int WINDOW = 33554432;
    // A screenshot read by the agent makes one line of several megabytes. Losing it would lose the end of the turn.
    private const int LINE = 8388608;
    private int $offset = 0;
    private ?VisibleEvents $reader = null;
    private array $recent = [];
    private ?array $pending = null;
    private int $next = 0;
    private int $heartbeat = 0;
    private ?string $profile = null;
    private readonly array $binding;
    private int $checkedPrefix = 0;
    private bool $privatePrefix = false;

    /** Verify the omitted prefix once, including any record straddling the snapshot boundary. */
    private function knownAudience(int $boundary): bool
    {
        if ($this->client !== AgentClient::Claude || $this->privatePrefix) return false;
        if (fseek($this->stream, $this->checkedPrefix) !== 0) return false;
        while ($this->checkedPrefix < $boundary) {
            $line = fgets($this->stream, self::LINE * 2 + 1);
            $record = $line && str_ends_with($line, "\n") ? json_decode($line, true, 64) : null;
            if (!is_array($record) || VisibleEvents::privateNotice($record)) {
                $this->privatePrefix = true;
                return false;
            }
            $this->checkedPrefix += strlen($line);
        }
        return true;
    }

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
            $this->profile = $this->reader = $this->pending = null;
            $this->recent = [];
            return;
        }
        $limit = $policy['catch_up'] ?? 1;
        $profile = $policy['mode'].'/'.$policy['detail'].'/'.$limit.'/'.$policy['revision'];
        if ($profile !== $this->profile || $this->pending && $policy['revision'] !== $this->pending['expected_revision']) {
            $this->reader = $this->pending = null;
            $this->recent = [];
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
                $this->recent = [];
                if ($this->offset > 0) {
                    if (!$this->knownAudience($this->offset)) $this->reader->incompleteAudience();
                    fseek($this->stream, $this->offset - 1);
                    if (fgetc($this->stream) !== "\n") {
                        // Only skip a partial record, including one over the line budget.
                        do {
                            $tail = fgets($this->stream, self::LINE + 1);
                        } while ($tail && !str_ends_with($tail, "\n") && ftell($this->stream)<$size);
                    }
                    $this->offset = ftell($this->stream);
                }
            }
            $events = [];
            if (fseek($this->stream, $this->offset) !== 0) {
                throw new RuntimeException('Unreadable transcript.');
            }
            while ($this->offset < $size && count($events) < 4) {
                $limitBytes = $this->client === AgentClient::Claude ? 2 * self::LINE : self::LINE;
                $line = fgets($this->stream, $limitBytes + 1);
                if (!$line || !str_ends_with($line, "\n")) {
                    if ($line && strlen($line) >= $limitBytes) {
                        $this->reader->gap = true;
                        $this->reader->incompleteAudience();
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
                    $this->reader->incompleteAudience();
                } else {
                    $entry = $this->reader->append($row, $this->offset, $policy['detail']);
                    if ($this->reader->relayed) {
                        $this->recent = [];
                    }
                    if ($entry) {
                        $this->recent[$entry['id']] = $entry;
                        if (count($this->recent) > $limit) {
                            array_shift($this->recent);
                        }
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
                $events = array_values($this->recent);
                if (count($events)<$limit && $size>self::WINDOW) {
                    $this->reader->gap = true;
                }
            }
            $this->pending = ['request_id' => (string) Uuid::v4(), 'expected_revision' => $policy['revision'],
                'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 120),
                'input' => $this->binding + ['events'=>$events, 'incomplete'=>$this->reader->gap, 'snapshot'=>$snapshot]];
            // Match the exact JSON encoding used by HttpsDeliveryTransport. Escaped
            // Unicode can exceed the wire budget even within the text limit.
            while (strlen(json_encode($this->pending, JSON_THROW_ON_ERROR)) > Json::MAX_BYTES) {
                $this->reader->gap = $this->pending['input']['incomplete'] = true;
                array_shift($this->pending['input']['events']);
            }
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
