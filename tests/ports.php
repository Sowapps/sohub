<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Application\{CaptureRequests, Context, LiveSubscriptions, PushSubscriptions};
use Sowapps\SoHub\Http\{Api, Web};
use Sowapps\SoHub\Protocol\{Fault, Operation};
use Symfony\Component\HttpFoundation\Request;

$push = new class implements PushSubscriptions {
    public array $calls = [];

    public function change(string $context, string $action, string $endpoint): array
    {
        $this->calls[] = [$context, $action, $endpoint];
        return $action === 'status' ? ['enabled' => true] : throw Fault::denied();
    }
};
$live = new class implements LiveSubscriptions {
    public array $calls = [];

    public function grant(Context $caller): ?array
    {
        $this->calls[] = $caller->id;
        return ['topic' => $caller->source];
    }
};
$origin = 'https://hub.test';
$web = new Web($f->registry, $f, $origin, $push, live: $live);
$browser = static fn (string $view, ?string $action = null) => $web->handle(Request::create(
    $origin.($action ? '/app/push' : '/app/live'), $action ? 'POST' : 'GET', server: [
        'HTTP_AUTHORIZATION' => 'Bearer test-web-phone', 'HTTP_ORIGIN' => $origin,
        'HTTP_X_SOHUB_VIEW' => $view, 'CONTENT_TYPE' => 'application/json',
    ], content: $action ? json_encode(['action' => $action, 'endpoint' => 'https://push.test/device']) : null));
$phone = $f->id('phone');
$stale = $f->id('other');
$f->check($browser($stale)->getStatusCode() === 403 && $browser($stale, 'status')->getStatusCode() === 403
    && !$live->calls && !$push->calls, 'A stale view cannot reach either subscription service');
$response = $browser($phone);
$f->check($response->getStatusCode() === 200 && $live->calls === [$phone]
    && json_decode($response->getContent(), true) === ['topic' => $f->id('phone.point')],
    'Live subscription uses the authenticated view and source');
$response = $browser($phone, 'status');
$f->check($response->getStatusCode() === 200 && json_decode($response->getContent(), true) === ['enabled' => true]
    && $push->calls === [[$phone, 'status', 'https://push.test/device']], 'Push status uses the supplied adapter');
$f->check($browser($phone, 'enable')->getStatusCode() === 403 && count($push->calls) === 2,
    'Push refusal reaches the browser');

$images = new class implements CaptureRequests {
    public array $calls = [];

    public function poll(string $context, string $contact, string $instance): ?string
    {
        $this->calls[] = [$context, $contact, $instance];
        return count($this->calls) === 1 ? 'ticket' : throw Fault::hidden();
    }
};
$api = new Api($f->registry, $f, images: $images);
$poll = static fn (string $binding, string $actor = 'host') => $api->handle(Request::create(Operation::Poll->path(),
    server: ['HTTP_AUTHORIZATION' => 'Bearer test-api-'.$actor, 'HTTP_SOHUB_CAPTURE' => $binding]));
$binding = $f->id('agent.point').'/'.$f->id('agent.run');
$f->check($poll($binding, 'phone')->getStatusCode() === 403 && $poll('bad')->getStatusCode() === 200
    && !$images->calls, 'Only an admitted host with a well-formed binding can claim a capture');
$granted = $poll($binding);
$f->check($granted->getStatusCode() === 200 && $granted->headers->get('SoHub-Capture') === 'ticket'
    && $images->calls === [[$f->id('host'), $f->id('agent.point'), $f->id('agent.run')]],
    'The host receives a capture ticket for the supplied binding');
$refused = $poll($binding);
$f->check(count($images->calls) === 2 && $refused->getStatusCode() === 200 && !$refused->headers->has('SoHub-Capture')
    && $refused->headers->get('SoHub-Idle-Seconds') === '1' && $refused->getContent() === $granted->getContent(),
    'A revoked capture leaves ordinary polling and pacing intact');
