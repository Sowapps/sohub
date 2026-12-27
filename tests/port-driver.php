<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Link\DeliveryTransport;
use Sowapps\SoHub\Link\HostSession;
use Sowapps\SoHub\Link\{DeliveryEvidence, LinkOutdated, LocalDelivery, MachineLink, SteeringStatus};
use Sowapps\SoHub\Link\SessionBinding;
use Sowapps\SoHub\Protocol\Operation;
use Symfony\Component\Uid\Uuid;

require dirname(__DIR__).'/vendor/autoload.php';
require __DIR__.'/cancel.php';

$binding = new class implements SessionBinding {
    public bool $live = false;
    public bool $ready = false;
    public function canRegister(): bool { return $this->live && $this->ready; }
    public function attached(): bool { return $this->live; }
};
$remote = new class implements DeliveryTransport {
    public array $calls = [];
    public function exchange(Operation $operation, array $parameters): string
    {
        $input = $parameters['input'];
        $this->calls[] = $input;
        $result = match ($operation) {
            Operation::Register => ['id'=>(string) Uuid::v7(), 'contact_point_id'=>(string) Uuid::v7(),
                'valid_until'=>$input['valid_until'], 'credential'=>'sample'],
            Operation::End => ['id'=>$input['contact_point_id']],
        };
        return json_encode(['request_id'=>$parameters['request_id'], 'result'=>$result], JSON_THROW_ON_ERROR);
    }
};
$issued = [];
$start = static function () use ($remote, $binding, &$issued) {
    return HostSession::register($remote, $binding, 'External runner', gmdate('Y-m-d\TH:i:s\Z', time() + 60),
        static function ($credential) use (&$issued) { $issued[] = $credential; },
        queueStatus: true, withheldStatus: true);
};
$binding->live = true;
if ($start() !== null || $remote->calls || $issued) throw new LogicException('Unready driver admitted.');
$binding->ready = true;
$session = $start();
$binding->ready = false;
if (!$session?->observe() || $issued !== ['sample'] || !$remote->calls[0]['queue_status']
    || !$remote->calls[0]['withheld_status']) throw new LogicException('External driver lost its lease or capabilities.');
$binding->live = false;
if ($session->observe() || $session->active() || $remote->calls[1]['contact_point_id'] !== $session->contact) {
    throw new LogicException('Lost instance still active.');
}
$binding->live = true;
if ($session->observe() || count($remote->calls) !== 2) throw new LogicException('A replacement inherited a lease.');
echo "External session driver, capabilities, pause and retirement passed.\n";

$binding->ready = true;
$managed = $start();
$managed->supervised();
$binding->live = false;
try {
    $managed->observe();
    throw new LogicException('A failed check did not stop the driver.');
} catch (Sowapps\SoHub\Link\LinkUnavailable) {
    if (count($remote->calls)!==3) throw new LogicException('A temporary failure retired the contact.');
}
$managed->end();
if ($managed->active() || count($remote->calls)!==4) throw new LogicException('Explicit end ignored.');
echo "An inconclusive managed probe stops delivery without closing the contact.\n";

$evidence = new class implements DeliveryEvidence {
    public ?array $value = null;
    public function acknowledgement(): ?array { return $this->value; }
    public function evidence(?array $ack, ?int $revision = null): void { $this->value = $ack; }
};
$evidence->value = ['expires_at'=>gmdate('c',time()+60), 'input'=>['evidence'=>'transmitted']];
$conflict = new class implements DeliveryTransport {
    public int $writes = 0;
    public function exchange(Operation $operation, array $parameters): string
    {
        if ($operation === Operation::Poll) return '{"result":{"items":[]}}';
        if ($operation !== Operation::Acknowledge) throw new LogicException('Unexpected operation.');
        ++$this->writes;
        throw new LinkOutdated();
    }
};
$machine = new MachineLink($conflict, [], $evidence);
$machine->poll();
$machine->poll();
if ($evidence->value || $conflict->writes !== 1) throw new LogicException('Rejected evidence retried.');
echo "Stale evidence cleared without a second write.\n";

// An independent driver can opt in, inspect an existing native entry on an
// empty page and report a blocked offer without reading or resending its body.
$observer = new class implements DeliveryEvidence, SteeringStatus {
    public bool $enabled = false;
    public bool $throttled = false;
    public array $events = [];
    public function acknowledgement(): ?array { return null; }
    public function evidence(?array $ack, ?int $revision = null): void { throw new LogicException('Unexpected receipt'); }
    public function hubQueue(): bool { return $this->enabled; }
    public function reviewQueue(?string $message): void { $this->events[] = $message; }
    public function blocked(string $message, string $contact, string $instance): void {
        if ($this->throttled) throw new Sowapps\SoHub\Link\LinkThrottled(60);
        $this->events[] = [$message, $contact, $instance];
    }
};
$polls = new class implements DeliveryTransport {
    public array $requests = [];
    public array $page = ['items'=>[]];
    public function exchange(Operation $operation, array $parameters): string {
        if ($operation !== Operation::Poll) throw new LogicException('Observation requested a body');
        $this->requests[] = $parameters;
        return json_encode(['result'=>$this->page], JSON_THROW_ON_ERROR);
    }
};
$directory = sys_get_temp_dir().'/sohub-observer-'.Uuid::v4();
if (!mkdir($directory,0700)) throw new RuntimeException();
try {
    $target = $session->contact;
    $instance = $session->instance;
    $link = new MachineLink($polls, [$target=>new LocalDelivery($directory, $target, $instance, null)], $observer);
    $link->poll();
    $native = (string) Uuid::v7();
    $held = (string) Uuid::v7();
    $polls->page['steer_message'] = $native;
    $observer->enabled = true;
    $link->poll();
    unset($polls->page['steer_message']);
    $polls->page['items'][] = ['contact_point_id'=>$target, 'instance'=>$instance, 'revision'=>1,
        'id'=>(string) Uuid::v7(), 'guide_at'=>gmdate('Y-m-d\TH:i:s\Z'), 'steer_message'=>$held,
        'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',time()+30)];
    $link->poll();
    if ($polls->requests !== [[],['hub_queue'=>$target],['hub_queue'=>$target]]
        || $observer->events !== [$native, null, [$held,$target,$instance]]) throw new LogicException('Inexact steering report');

    $gate = new class implements Sowapps\SoHub\Link\GuardedPrompt, Sowapps\SoHub\Link\DeliveryReadiness {
        public bool $open = false;
        public function ready(?string $delivery = null, ?int $guideAt = null): bool { return $this->open; }
        public function submitIfIdle(Sowapps\SoHub\Link\SubmissionRequest $request): Sowapps\SoHub\Link\Submission {
            throw new LogicException('A wake-up authorized a submission');
        }
    };
    $link = new MachineLink($polls, [$target=>new LocalDelivery($directory, $target, $instance, $gate)], $observer);
    $observer->enabled = false;
    $link->poll(wake:$wake);
    if ($wake) throw new LogicException('Unnegotiated early poll');
    $observer->enabled = true;
    $link->poll(wake:$wake);
    if (!$wake || $wake()) throw new LogicException('An unchanged busy session woke discovery');
    $heldWake = $wake;
    $observer->throttled = true;
    try {
        $link->poll(wake:$wake);
        throw new LogicException('Expected a refusal');
    } catch (Sowapps\SoHub\Link\LinkThrottled $refusal) {
        if ($wake || $refusal->seconds !== 60) throw new LogicException('A refused poll armed an early wake');
    }
    $observer->throttled = false;
    $polls->page = ['items'=>[]]; // Withdrawn while still at the hub.
    $gate->open = true;
    if (!$heldWake() || count($polls->requests) !== 6) throw new LogicException('Expected only a local readiness check');
    $link->poll(advanced:$advanced, wake:$wake);
    if ($wake || $advanced || count($polls->requests) !== 7) throw new LogicException('A withdrawn offer survived rediscovery');
} finally {
    rmdir($directory);
}
echo "Negotiated queue reporting without authority to submit passed.\n";
