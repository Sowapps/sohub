<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Application\{CaptureRequests, Context, LiveSubscriptions, PushNotices, PushRecovery, PushSubscriptions};
use Sowapps\SoHub\Http\{Api, Web};
use Sowapps\SoHub\Protocol\{Fault, Operation};
use Symfony\Component\HttpFoundation\Request;

$push = new class implements PushSubscriptions, PushRecovery, PushNotices {
    public array $calls = [];
    public array $recoveries = [];
    public array $wakes = [];
    public array $checks = [];

    public function current(string $context, string $endpoint, array $notices): array
    {
        $this->checks[] = [$context,$endpoint,$notices];
        return [true,false,true];
    }

    public function recover(string $context, string $endpoint, string $previous = ''): array
    {
        $this->recoveries[] = [$context,$endpoint,$previous];
        return ['enabled'=>true];
    }

    public function wake(string $context, string $endpoint, string $requestId): array
    {
        $this->wakes[] = [$context,$endpoint,$requestId];
        return [];
    }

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
$browser = static fn (string $view, ?string $action = null, array $extra = []) => $web->handle(Request::create(
    $origin.($action ? '/app/push' : '/app/live'), $action ? 'POST' : 'GET', server: [
        'HTTP_AUTHORIZATION' => 'Bearer test-web-phone', 'HTTP_ORIGIN' => $origin,
        'HTTP_X_SOHUB_VIEW' => $view, 'CONTENT_TYPE' => 'application/json',
    ], content: $action ? json_encode(['action' => $action, 'endpoint' => 'https://push.test/device'] + $extra) : null));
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
$worker = static fn (string $action, array $extra = []) => $web->handle(Request::create($origin.'/app/push', 'POST', server: [
    'HTTP_AUTHORIZATION' => 'Bearer test-web-phone', 'HTTP_ORIGIN' => $origin, 'CONTENT_TYPE' => 'application/json',
], content: json_encode(['action' => $action, 'endpoint' => 'https://push.test/device'] + $extra)));
$f->check($worker('recover', ['previous'=>'https://push.test/old'])->getStatusCode() === 200
    && $browser($stale, 'recover')->getStatusCode() === 403
    && $push->recoveries === [[$phone,'https://push.test/device','https://push.test/old']]
    && $worker('enable')->getStatusCode() === 403 && count($push->calls) === 2,
    'Without a view the worker can recover but never enable, and a stale view cannot recover');
$wakeId = (string) \Symfony\Component\Uid\Uuid::v4();
$visible = [['contact'=>$f->id('phone.point'),'kind'=>'message'],['contact'=>$f->id('agent.point'),'kind'=>'permission']];
foreach ([[], array_fill(0,17,$visible[0]), [['contact'=>'invalid','kind'=>'message']],
    [['contact'=>$visible[0]['contact'],'kind'=>'content']], [$visible[0]+['extra'=>1]]] as $bad) {
    $f->check($browser($phone,'current',['notices'=>$bad])->getStatusCode()===400,'Refuse malformed notice checks');
}
$f->check($worker('current',['notices'=>$visible])->getStatusCode()===403
    && $browser($stale,'current',['notices'=>$visible])->getStatusCode()===403 && !$push->checks,
    'Only the current exact view can revalidate displayed notifications');
$response = $browser($phone,'current',['notices'=>$visible]);
$answer=json_decode($response->getContent(),true);
$f->check($response->getStatusCode()===200 && $answer['current']===[true,false]
    && $answer['restore_reply']===[1] && $answer['reply_title']==='Action required · Reply requested'
    && $push->checks===[[$phone,'https://push.test/device',[...$visible,['kind'=>'reply','contact'=>$visible[1]['contact']]]]],
    'Only promote a still pending question under a cleared permission at that same index');
$f->check($worker('wake', ['request_id'=>$wakeId])->getStatusCode() === 200
    && $worker('wake', ['request_id'=>null])->getStatusCode() === 400
    && $browser($stale, 'wake')->getStatusCode() === 403
    && $push->wakes === [[$phone,'https://push.test/device',$wakeId]],
    'Only the current worker can present the wake request ID to the recovery port');

$images = new class implements CaptureRequests {
    public array $calls = [];

    public function poll(string $context, string $contact, string $instance): ?Sowapps\SoHub\Protocol\CaptureClaim
    {
        $this->calls[] = [$context, $contact, $instance];
        return count($this->calls) === 1 ? new Sowapps\SoHub\Protocol\CaptureClaim('ticket',10,25000) : throw Fault::hidden();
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
    && $granted->headers->get('SoHub-Capture-Window') === 'ticket/10/25000'
    && $images->calls === [[$f->id('host'), $f->id('agent.point'), $f->id('agent.run')]],
    'The host receives a capture ticket for the supplied binding');
$refused = $poll($binding);
$f->check(count($images->calls) === 2 && $refused->getStatusCode() === 200 && !$refused->headers->has('SoHub-Capture')
    && $refused->headers->get('SoHub-Idle-Seconds') === '1' && $refused->getContent() === $granted->getContent(),
    'A revoked capture leaves ordinary polling and pacing intact');
