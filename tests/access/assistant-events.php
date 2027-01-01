<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Application\{AssistantNotification, Callback};
use Sowapps\SoHub\Http\Mcp\Transport;
use Sowapps\SoHub\Infrastructure\{AssistantCallback, AssistantSubscriptions, AssistantWakeQueue, McpSessions};
use Sowapps\SoHub\Protocol\Operation;
use Symfony\Component\HttpFoundation\Request;

$environment = [];
foreach (['SOHUB_EVENT_CALLBACK_ORIGIN','SOHUB_PUSH_KEY'] as $name) $environment[$name] = getenv($name);
try {
    putenv('SOHUB_PUSH_KEY='.base64_encode(random_bytes(32)));
    foreach ([''=>false,'https://events.example.org/'=>false,'https://events.example.org'=>true] as $origin=>$valid) {
        putenv('SOHUB_EVENT_CALLBACK_ORIGIN='.$origin);
        $f->check((AssistantSubscriptions::configured($store)!==null)===$valid,'Isolate optional event configuration');
    }
} finally {
    foreach ($environment as $name=>$value) putenv($value===false ? $name : $name.'='.$value);
}
$receiver = new class implements Callback {
    public array $attempts = [];
    public int $status = 200;
    public bool $echo = true;
    public ?Closure $duringSend = null;
    public function post(string $url, array $headers, string $body): array
    {
        $this->attempts[] = [$headers,$body];
        if ($this->duringSend) ($this->duringSend)();
        $data = json_decode($body,true,flags:JSON_THROW_ON_ERROR);
        return [$this->status,json_encode(['challenge'=>$this->echo ? ($data['challenge'] ?? '') : 'wrong'])];
    }
};
$destination = new AssistantCallback('https://events.example.org');
foreach (['http://events.example.org/path','https://events.example.org@localhost/path',
    'https://127.0.0.1/path','https://events.example.org:8080/path','https://events.example.org/path#bad'] as $url) {
    $f->check($destination->post($url,[],'')===[0,''],'Invalid destination refused without connection');
}
$subscriptions = new AssistantSubscriptions($store,new AssistantNotification($receiver),random_bytes(32));
$queue = new AssistantWakeQueue($store,$subscriptions);
$eventRpc = static function ($access,$method,$params=[]) use ($f,$bearer,$store,$subscriptions) {
    $transport = new Transport($f->registry,$bearer,new McpSessions($store),[],$subscriptions);
    $params['_meta'] = ['io.modelcontextprotocol/protocolVersion'=>'2026-07-28',
        'io.modelcontextprotocol/clientCapabilities'=>(object)[]];
    $response = $transport->handle(Request::create('/mcp','POST',server:[
        'HTTP_AUTHORIZATION'=>'Bearer '.$access,'CONTENT_TYPE'=>'application/json',
        'HTTP_ACCEPT'=>'application/json, text/event-stream','HTTP_MCP_PROTOCOL_VERSION'=>'2026-07-28',
        'HTTP_MCP_METHOD'=>$method,
    ],content:json_encode(['jsonrpc'=>'2.0','id'=>12,'method'=>$method,'params'=>$params],JSON_THROW_ON_ERROR)));
    return json_decode($response->getContent() ?: '{}',true,flags:JSON_THROW_ON_ERROR);
};
$f->check(!isset($eventRpc($token,'server/discover')['result']['capabilities']['events']), 'No event authority by default');
$monitor = $redeem(['chat','events','peer']);
$access = $monitor['access_token'];
$subject = $f->registry->view($identify($access));
$f->check(isset($eventRpc($access,'server/discover')['result']['capabilities']['events']), 'Optional discovery');
$definition = $eventRpc($access,'events/list')['result']['events'][0];
$f->check($definition['inputSchema']['properties']['stream']['enum']===['personal','peer'],'Exactly the authorized streams');
$signing = random_bytes(32);
$subscription = ['name'=>'message.created','arguments'=>['stream'=>'personal'],'delivery'=>[
    'mode'=>'webhook','url'=>'https://events.example.org/fixture','secret'=>'whsec_'.base64_encode($signing)]];
$subscribe = fn ($params) => $eventRpc($access,'events/subscribe',$params);
$f->check(isset($eventRpc($token,'events/subscribe',$subscription)['error']),'No unapproved subscriptions');
$f->check(isset($subscribe(['arguments'=>['stream'=>'other']]+$subscription)['error']),'Invalid filter refused');
$receiver->echo = false;
$f->check($subscribe($subscription)['error']['code']===-32015,'Invalid verification echo');
$receiver->echo = true;
$accepted = $subscribe($subscription)['result'];
$f->check($subscribe($subscription)['result']['id']===$accepted['id'] && count($receiver->attempts)===2,
    'Refresh reuses verified destination');
$record = $f->sql('SELECT sealed FROM assistant_subscription WHERE id=?',[$accepted['id']])->fetchColumn();
$f->check(!str_contains($record,'fixture') && !str_contains($record,base64_encode($signing)),'Callback and key sealed');
$signal = $call(Operation::Send,$send($subject->source,'Private words'),202);
$queue->tick();
[$headers,$body] = $receiver->attempts[2];
$event = json_decode($body,true,flags:JSON_THROW_ON_ERROR);
$timestamp = substr($headers[2],strlen('webhook-timestamp: '));
$signature = base64_encode(hash_hmac('sha256',$event['eventId'].'.'.$timestamp.'.'.$body,$signing,true));
$f->check($headers[3]==='webhook-signature: v1,'.$signature && $event['data']===['message_id'=>$signal['id']]
    && !str_contains($body,'Private words'),'Signed reference, no content');
$queue->tick();
$f->check(count($receiver->attempts)===3,'No duplicate after callback acceptance');
$f->check($latest()['wake']==='callback accepted' && $latest()['latest']==='waiting for receipt',
    'Accepted callback does not imply receipt');
$unread = $tool($access,Operation::Inbox,['scope'=>'all'])['items'][0];
$f->check($unread['message_id']===$signal['id'], 'Webhook acceptance does not acknowledge the message');
$tool($access,Operation::Receive,['expected_revision'=>$unread['revision']]
    + $write('event.accept',['delivery_id'=>$unread['id']]));
$f->check(!$tool($access,Operation::Inbox,['scope'=>'all'])['items'],'Only explicit receipt consumes the delivery');
$expireTrial($signal['id']);
$f->check($latest()['latest']==='receipt recorded','Deadline preserves an explicit receipt');
$stop = $subscription;
unset($stop['delivery']['secret']);
foreach ([1,2] as $i) $f->check(isset($eventRpc($access,'events/unsubscribe',$stop)['result']),'Idempotent removal');
$call(Operation::Send,$send($subject->source,'Recover later'),202);
$queue->tick();
$f->check(count($receiver->attempts)===3 && count($tool($access,Operation::Inbox,['scope'=>'all'])['items'])===1,
    'No subscription required for recovery');
$expireTrial($call(Operation::Send,$send($subject->source,'No receipt'),202)['id']);
$f->check($latest()['latest']==='expired','Report an elapsed deadline on an unanswered message');
