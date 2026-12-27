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
    public array $events = [];
    public function acknowledgement(): ?array { return null; }
    public function evidence(?array $ack, ?int $revision = null): void { throw new LogicException('Unexpected receipt'); }
    public function hubQueue(): bool { return $this->enabled; }
    public function reviewQueue(?string $message): void { $this->events[] = $message; }
    public function blocked(string $message, string $contact, string $instance): void {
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
} finally {
    rmdir($directory);
}
echo "Negotiated queue reporting without authority to submit passed.\n";
