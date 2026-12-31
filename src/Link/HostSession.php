<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

use Sowapps\SoHub\Protocol\Contract;
use Sowapps\SoHub\Protocol\Json;
use Sowapps\SoHub\Protocol\Operation;
use Symfony\Component\Uid\Uuid;
use UnexpectedValueException;

// One local selection per object. A supervisor must check it on each poll.
// Observing a live binding cannot establish readiness for input.
final class HostSession implements VerifiedPublisherSession
{
    private ?array $closing = null;
    private bool $ended = false;
    private bool $supervised = false;

    private function __construct(
        private readonly DeliveryTransport $host,
        public readonly SessionBinding $binding,
        public readonly string $instance,
        public readonly string $contact,
        private int $until,
        public readonly ?string $recipient,
    ) {}

    /** @param callable(string): void $receiveSecret */
    public static function register(DeliveryTransport $host, SessionBinding $binding, string $name, string $until,
        callable $receiveSecret, bool $sharing = false, bool $outbound = false, bool $images = false,
        bool $steering = false, ?string $threadKey = null,
        bool $queueStatus = false, bool $withheldStatus = false): ?self
    {
        if (!$binding->canRegister()) {
            return null;
        }
        $instance = (string) Uuid::v4();
        $result = self::write($host, Operation::Register,
            self::intent(['instance' => $instance, 'name' => $name, 'valid_until' => $until]
                + ($queueStatus ? ['queue_status' => true] : [])
                + ($withheldStatus ? ['withheld_status' => true] : [])
                + ($threadKey ? ['thread_key' => $threadKey] : [])
                + ($steering ? ['steering' => true] : [])
                + ($images ? ['images' => true] : []) + ($sharing ? ['sharing' => true] : []) + ($outbound ? ['outbound' => true] : [])));
        $session = new self($host, $binding, $instance, $result->contact_point_id, strtotime($until), $result->recipient_id ?? null);
        if (!$session->observe()) {
            return null;
        }
        try {
            $receiveSecret($result->credential ?? throw new UnexpectedValueException('Missing session credential.'),
                $session->recipient);
        } catch (\Throwable $error) {
            $session->end();
            throw $error;
        }
        return $session;
    }

    // Only the pinned local driver can resume the same instance and deadline.
    public static function resume(DeliveryTransport $host, SessionBinding $binding, array $pin, string $until): self
    {
        if ($pin['deadline'] !== $until || !Uuid::isValid($pin['contact']) || !Uuid::isValid($pin['instance'])
            || !Uuid::isValid($pin['recipient']) || !$binding->attached() || time() >= strtotime($until)) {
            throw new UnexpectedValueException('Invalid handover.');
        }
        return new self($host, $binding, $pin['instance'], $pin['contact'], strtotime($until), $pin['recipient']);
    }

    // The local controller sends a new bound only after the server and
    // both process identities agreed. Never resurrect an ended instance.
    public function extend(int $until): void
    {
        if (!$this->active() || $until !== $this->until + 28800 || $until > time()+86400) {
            throw new UnexpectedValueException('Invalid lease continuation.');
        }
        $this->until = $until;
    }

    public function active(): bool
    {
        return !$this->ended && !$this->closing && time() < $this->until;
    }

    /** A replacement driver verifies the live pairing before it announces availability. */
    public function verifyContact(): void
    {
        $op = Operation::Observe;
        $response = Json::object($this->host->exchange($op,
            ['contact_point_id'=>$this->contact, 'instance'=>$this->instance]));
        Contract::received($op, $response);
        if ($response->result->id !== $this->contact || !$this->observe()) {
            throw new UnexpectedValueException('Unconfirmed session.');
        }
    }

    /** A fresh host read on each page. Never convert a read into an actionable submission. */
    public function original(string $message): array
    {
        $op = Operation::Original;
        $response = Json::object($this->host->exchange($op,
            ['contact_point_id'=>$this->contact, 'instance'=>$this->instance, 'message_id'=>$message]));
        Contract::received($op, $response);
        $result = $response->result;
        if ($result->contact_point_id !== $this->contact || $result->instance !== $this->instance
            || $result->recipient_id !== $this->recipient || $result->messages[0]->message_id !== $message
            || !IncomingAttachments::valid($result->messages) || !$this->observe()) {
            throw new UnexpectedValueException('Unconfirmed delivery.');
        }
        $rows = $images = $attempts = [];
        $bytes = 0;
        foreach ($result->messages as $part) {
            $id = $part->message_id;
            $body = $part->content;
            Contract::text($body->text);
            $parent = $part->reply_context ?? null;
            $bytes += strlen($body->text);
            if ($bytes > 16384 || isset($rows[$id]) || isset($attempts[$part->attempt_id])
                || !in_array($part->channel,['web','phone'],true) || $part->channel !== $result->messages[0]->channel
                || ($parent->id ?? null) === $id) throw new UnexpectedValueException('Invalid original group.');
            $attempts[$part->attempt_id] = true;
            $row = ['id'=>$id, 'text'=>$body->text, 'images'=>$body->images ?? []];
            if (isset($body->documents)) $row['documents'] = $body->documents;
            if ($parent) $row['reply_context'] = $parent;
            if (isset($body->answers)) {
                if (count($result->messages) !== 1 || !$parent || $row['images'] || isset($row['documents'])) {
                    throw new UnexpectedValueException('Invalid original answer.');
                }
                $row += ['in_reply_to'=>$parent->id,'answers'=>$body->answers];
            }
            foreach ($row['images'] as $image) {
                $images[$image] = [$part->attempt_id, $id];
            }
            $rows[$id] = $row;
        }
        // Keep the unsplit values in memory for classification and byte limits across page boundaries.
        return ['pages'=>IncomingPages::split($rows),'images'=>$images,'rows'=>$rows];
    }

    // After recovery is armed an inconclusive probe must not retire the
    // remote contact. The supervisor independently checks the exact process.
    public function supervised(): void
    {
        $this->supervised = true;
    }

    public function observe(): bool
    {
        if (time() >= $this->until) {
            $this->ended = true;
        }
        if ($this->ended) {
            return false;
        }
        if ($this->closing || !$this->binding->attached()) {
            if (!$this->closing && $this->supervised) throw new LinkUnavailable('Local binding unavailable.');
            $this->end();
            return false;
        }
        return true;
    }

    public function report(string $client, string $state, ?string $server, ?string $project, ?string $incident=null, array $milestones=[]): void
    {
        $now = time();
        $result = self::write($this->host, Operation::Activity, [
            'request_id'=>(string) Uuid::v7(), 'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',$now+12),
            'input'=>['contact_point_id'=>$this->contact,'instance'=>$this->instance,
                'observed_at'=>gmdate('Y-m-d\TH:i:s\Z',$now),'client'=>$client,'state'=>$state]
                + $milestones + array_filter(compact('server','project','incident'),static fn ($label)=>$label!==null),
        ]);
        if ($result->id !== $this->contact) throw new UnexpectedValueException('Unexpected observation.');
    }

    public function end(): void
    {
        if (!$this->ended) {
            $this->closing ??= self::intent(['instance' => $this->instance, 'contact_point_id' => $this->contact]);
            $result = self::write($this->host, Operation::End, $this->closing);
            if ($result->id !== $this->contact) {
                throw new UnexpectedValueException('Unexpected contact.');
            }
            $this->ended = true;
        }
    }

    private static function intent(array $input): array
    {
        return ['request_id' => (string) Uuid::v4(),
            'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 30), 'input' => $input];
    }

    private static function write(DeliveryTransport $host, Operation $op, array $intent): \stdClass
    {
        $response = Json::object($host->exchange($op, $intent));
        Contract::received($op, $response);
        if ($response->request_id !== $intent['request_id']) {
            throw new UnexpectedValueException('Unrelated host response.');
        }
        return $response->result;
    }
}
