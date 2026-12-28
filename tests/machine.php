<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Link\DeliveryTransport;
use Sowapps\SoHub\Link\DiscoverySignal;
use Sowapps\SoHub\Link\GuardedPrompt;
use Sowapps\SoHub\Link\LocalDelivery;
use Sowapps\SoHub\Link\MachineLink;
use Sowapps\SoHub\Link\Submission;
use Sowapps\SoHub\Link\SubmissionRequest;
use Sowapps\SoHub\Protocol\Operation;
use Symfony\Component\HttpFoundation\Request;

// A signal only advances discovery. Silence, noise and loss of the observer
// must preserve polling, while a burst must not create one poll per byte.
(static function (Fixture $f): void {
    [$reader,$writer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
    $hint = new DiscoverySignal($reader);
    $hint->wait(1000);
    $f->check(!$hint->ready(), 'An idle timeout is not a notification');
    fwrite($writer, 'bad');
    $hint->wait(500000);
    $f->check(!$hint->ready(), 'A malformed notification does not authorize an early poll');
    fwrite($writer, '!!!');
    $hint->wait(500000);
    $f->check($hint->ready() && !$hint->ready(), 'Coalesce an entire burst');
    fwrite($writer, '!');
    $f->check(!$hint->ready(), 'Keep the cooldown even with more traffic');
    fclose($writer);
    $f->check(!$hint->ready(), 'A closed pipe cannot dispatch a message');
    $hint->wait(1000);
    $f->check(!$hint->ready(), 'No repeated wake after a lost observer');
    fclose($reader);
})($f);

$transport = new class($f) implements DeliveryTransport {
    public array $calls = [];
    public ?Operation $drop = null;
    public int $outage = 0;
    public bool $mismatch = false;
    public bool $changed = false;
    public bool $delayed = false;
    public int $throttleAck = 0;
    public int $ackLosses = 0;
    public array $ack = [];

    public function __construct(private Fixture $f) {}

    public function exchange(Operation $operation, array $parameters): string
    {
        $this->calls[] = $operation;
        if ($operation === Operation::Acknowledge && $this->throttleAck) {
            --$this->throttleAck;
            if ($this->ack) $this->f->check($parameters === $this->ack, 'Repeated refusal preserves evidence');
            $this->ack = $parameters;
            throw new Sowapps\SoHub\Link\LinkThrottled(1);
        }
        if ($this->ack) {
            $this->f->check($operation === Operation::Acknowledge && $this->ack === $parameters,
                'Only the refused evidence is resubmitted with identical intent');
            $this->ack = [];
        }
        if ($this->outage > 0) {
            --$this->outage;
            throw new Sowapps\SoHub\Link\LinkUnavailable('Unavailable');
        }
        if ($operation === Operation::Dispatch && $this->changed) {
            // A person forces or withdraws the message between the poll and this request.
            $this->f->sql('UPDATE delivery SET revision = revision + 1 WHERE id = ?', [$parameters['input']['delivery_id']]);
            $this->changed = false;
        }
        $send = $operation->writes();
        $request = Request::create($operation->path(), $send ? 'POST' : 'GET', $send ? [] : $parameters, server: [
            'HTTP_AUTHORIZATION' => 'Bearer test-api-host', 'CONTENT_TYPE' => 'application/json',
        ], content: $send ? json_encode($parameters, JSON_THROW_ON_ERROR) : null);
        $result = $this->f->api->handle($request);
        if ($operation === Operation::Acknowledge && $this->ackLosses > 0) {
            --$this->ackLosses;
            throw new Sowapps\SoHub\Link\LinkUnavailable('Lost again');
        }
        // As the HTTPS transport does for a write prepared from an older state.
        if ($result->getStatusCode() === 409 && $operation === Operation::Dispatch) {
            throw new Sowapps\SoHub\Link\LinkOutdated('The state has changed.');
        }
        if (!$result->isSuccessful()) {
            throw new LogicException('Unexpected host refusal: '.$result->getContent());
        }
        if ($operation === $this->drop) {
            $this->drop = null;
            if ($operation === Operation::Acknowledge) $this->ack = $parameters;
            throw new Sowapps\SoHub\Link\LinkUnavailable('Lost reply');
        }
        if ($operation === Operation::Dispatch && $this->delayed) {
            $this->delayed = false;
            $value = json_decode($result->getContent(),true,flags:JSON_THROW_ON_ERROR);
            $this->f->sql("UPDATE delivery_attempt SET submit_before = now()-interval '1 second' WHERE id=?",
                [$value['result']['attempt_id']]);
            $value['result']['submit_before']=gmdate('Y-m-d\TH:i:s\Z',time()-1);
            return json_encode($value,JSON_THROW_ON_ERROR);
        }
        if ($operation === Operation::Dispatch && $this->mismatch) {
            $this->mismatch = false;
            $value = json_decode($result->getContent(), true, flags: JSON_THROW_ON_ERROR);
            $value['result']['id'] = $this->f->id('foreign-delivery');
            return json_encode($value, JSON_THROW_ON_ERROR);
        }
        return $result->getContent();
    }
};
$prompt = new class implements GuardedPrompt {
    public bool $busy = true;
    public array $writes = [];

    public function submitIfIdle(SubmissionRequest $request): Submission
    {
        if ($this->busy) {
            return Submission::Deferred;
        }
        $this->writes[] = $request->text;
        return Submission::Transmitted;
    }
};
$point = $f->id('agent.point');
$instance = $f->id('agent.run');
$dir = sys_get_temp_dir().'/sohub-machine-'.bin2hex(random_bytes(12));
if (!mkdir($dir, 0700)) {
    throw new RuntimeException('Cannot initialize a private test journal.');
}
try {
    $outgoing = $f->write('machine-test', 'Literal message for the test driver');
    $sent = $f->api('phone', 'messages.send.v1', 202, $outgoing)['result'];
    $get = 'messages.get.v1?message_id='.$sent['id'];
    foreach ([[], [$point => new LocalDelivery($dir, $point, $instance, null)],
        [$point => new LocalDelivery($dir, $point, $f->id('reused-instance'), $prompt)]] as $bindings) {
        $transport->calls = [];
        (new MachineLink($transport, $bindings))->poll();
        $f->check($transport->calls === [Operation::Poll], 'No content requested without an exact guarded local target');
    }
    $link = new MachineLink($transport, [$point => new LocalDelivery($dir, $point, $instance, $prompt)]);
    $transport->calls = [];
    $transport->outage = 4;
    try {
        $link->poll(null, static fn (int $attempt) => $attempt < 2);
        throw new LogicException('Expected bounded discovery');
    } catch (Sowapps\SoHub\Link\LinkUnavailable) {
        $f->check($transport->calls === [Operation::Poll, Operation::Poll] && !$prompt->writes,
            'Discontinued discovery never requests content');
    }
    $link->poll(null, static fn (int $attempt) => $attempt < 3);
    $f->check($transport->calls === [...array_fill(0, 5, Operation::Poll), Operation::Dispatch, Operation::Acknowledge]
        && !$prompt->writes, 'Discovery can resume after successive outages without repeating a write');
    $transport->calls = [];
    $transport->drop = Operation::Poll;
    $link->poll();
    $f->check($transport->calls === [Operation::Poll, Operation::Poll, Operation::Dispatch, Operation::Acknowledge],
        'One read reconnect cannot duplicate dispatch');
    $state = $f->api('phone', $get, 200)['result']['deliveries'][0];
    $f->check(!$prompt->writes && $state['state'] === 'recorded' && $state['revision'] === 5,
        'A busy client remains pending');
    $transport->calls = [];
    $transport->changed = true;
    $link->poll();
    $f->check($transport->calls === [Operation::Poll, Operation::Dispatch] && !$prompt->writes,
        'A message changed since the poll is skipped without ending the link');
    $prompt->busy = false;
    $transport->throttleAck = 2;
    $link->poll();
    $link->poll();
    $f->check($prompt->writes === [$outgoing['input']['content']['text']], 'Single local submission');
    $f->check($f->api('phone', $get, 200)['result']['deliveries'][0]['state'] === 'transmitted',
        'No implicit read or receipt');
    $delayed=$f->api('phone','messages.send.v1',202,$f->write('delayed-input'))['result'];
    $transport->delayed=true;
    $link->poll();
    $f->check(count($prompt->writes)===1 && $f->api('phone','messages.get.v1?message_id='.$delayed['id'],200)
        ['result']['deliveries'][0]['state']==='recorded','Nothing typed too late, and the message returns to the queue');
    $link->poll();
    $f->check(count($prompt->writes)===2 && $f->api('phone','messages.get.v1?message_id='.$delayed['id'],200)
        ['result']['deliveries'][0]['state']==='transmitted','It is then typed exactly once');
    $f->api('phone', 'messages.send.v1', 202, $f->write('double-loss'));
    $transport->ackLosses = 2;
    $transport->calls = [];
    $before = count($prompt->writes);
    try {
        $link->poll();
        throw new LogicException('Expected an unresolved acknowledgement');
    } catch (Sowapps\SoHub\Link\LinkUnavailable) {
        $f->check($transport->calls === [Operation::Poll,Operation::Dispatch,Operation::Acknowledge,Operation::Acknowledge]
            && count($prompt->writes)===$before+1, 'Only one immediate retry, no second input');
    }
    foreach ([Operation::Dispatch, Operation::Acknowledge, null] as $i => $drop) {
        $case = $f->api('phone', 'messages.send.v1', 202, $f->write('disruption-'.$i))['result'];
        $transport->drop = $drop;
        $transport->mismatch = $drop === null;
        $before = count($prompt->writes);
        try {
            $link->poll(null, static fn () => throw new LogicException('Write replay attempted'));
            $f->check($drop === Operation::Acknowledge && !$transport->ack,
                'Lost acknowledgement resolved immediately with the same request and no second write');
        } catch (RuntimeException $error) {
            $f->check($drop === null ? $error instanceof UnexpectedValueException : $error->getMessage() === 'Lost reply',
                'Disrupted response');
        }
        $transport->calls = [];
        $link->poll();
        $f->check($transport->calls === [Operation::Poll]
            && count($prompt->writes) === $before + (int) ($drop === Operation::Acknowledge),
            'Neither a lost response nor unrelated content permits another submission');
        // Expire the isolated case before exercising the next loss on the same pair.
        $f->sql("UPDATE delivery_attempt SET submit_before = now()-interval '1 second' WHERE delivery_id=?",
            [$case['deliveries'][0]['id']]);
        $f->sql("UPDATE message SET expires_at = now()-interval '1 second' WHERE id=?", [$case['id']]);
    }
} finally {
    foreach (glob($dir.'/*') as $path) {
        unlink($path);
    }
    rmdir($dir);
}

foreach (['http://hub.test', 'https://hub.test/path', 'https://user@hub.test', 'https://hub.test?url=other',
    'https://hub.test:65536', "https://hub.test\n"] as $origin) {
    try {
        new \Sowapps\SoHub\Link\HttpsDeliveryTransport($origin, 'fixture');
        throw new LogicException('Invalid origin accepted');
    } catch (InvalidArgumentException) {
        $f->check(true, 'Invalid host origin rejected');
    }
}
foreach (['', "a\r\nAuthorization: Bearer another"] as $credential) {
    try {
        new \Sowapps\SoHub\Link\HttpsDeliveryTransport('https://hub.test', $credential);
        throw new LogicException('Invalid credential accepted');
    } catch (InvalidArgumentException) {
        $f->check(true, 'Malformed host credential rejected');
    }
}
foreach (['https://hub.test', 'https://sohub-account.forge.sowapps.com', 'http://127.0.0.1:8101'] as $origin) {
    try {
        new \Sowapps\SoHub\Link\HttpsDeliveryTransport($origin, 'fixture', true);
        throw new LogicException('Unexpected development destination accepted');
    } catch (InvalidArgumentException) {
        $f->check(true, 'Loopback transport restricted to development API and MCP');
    }
}
foreach (['sohub' => '/mcp', 'sohub-mcp' => '/api/v1/deliveries.poll.v1'] as $hostName => $wrongPath) {
    $dev = new \Sowapps\SoHub\Link\HttpsEndpoint("https://$hostName.forge.sowapps.com", 'fixture', true);
    try {
        $dev->request($wrongPath, null, []);
        throw new LogicException('Crossed development routes');
    } catch (InvalidArgumentException) {
        $f->check(true, 'Loopback API and MCP roles cannot be exchanged');
    }
}
$https = new \Sowapps\SoHub\Link\HttpsDeliveryTransport('https://hub.test', 'fixture');
try {
    $https->exchange(Operation::Devices, []);
    throw new LogicException('Host transport attempted a regular operation');
} catch (InvalidArgumentException) {
    $f->check(true, 'Host transport limited to delivery operations');
}
