<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Link\DeliveryTransport;
use Sowapps\SoHub\Link\HostSession;
use Sowapps\SoHub\Link\{DeliveryEvidence, LinkOutdated, MachineLink};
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
