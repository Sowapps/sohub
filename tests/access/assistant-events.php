<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Application\{AssistantNotification, Callback};
use Sowapps\SoHub\Http\Mcp\Transport;
use Sowapps\SoHub\Infrastructure\{AssistantCallback, AssistantSubscriptions, AssistantWakeQueue, McpSessions};
use Sowapps\SoHub\Protocol\Operation;
use Symfony\Component\HttpFoundation\Request;

$environment = [];
foreach (['SOHUB_EVENT_CALLBACK_ORIGIN','SOHUB_EVENT_CALLBACK_DOMAINS','SOHUB_PUSH_KEY'] as $name) {
    $environment[$name] = getenv($name);
}
try {
    putenv('SOHUB_PUSH_KEY='.base64_encode(random_bytes(32)));
    putenv('SOHUB_EVENT_CALLBACK_DOMAINS');
    foreach ([''=>false,'https://events.example.org/'=>false,'https://events.example.org'=>true] as $origin=>$valid) {
        putenv('SOHUB_EVENT_CALLBACK_ORIGIN='.$origin);
        $f->check((AssistantSubscriptions::configured($store)!==null)===$valid,'Isolate optional event configuration');
    }
    putenv('SOHUB_EVENT_CALLBACK_ORIGIN=');
    foreach (['example.org, service.example.net'=>true,'*.example.org'=>false,'com'=>false,
        'example.org,'=>false,'example.org,https://example.net'=>false,'127.0.0.1'=>false] as $domains=>$valid) {
        putenv('SOHUB_EVENT_CALLBACK_DOMAINS='.$domains);
        $f->check((AssistantSubscriptions::configured($store)!==null)===$valid,'Explicit event domain list');
    }
    putenv('SOHUB_EVENT_CALLBACK_ORIGIN=https://bad.example.org/');
    putenv('SOHUB_EVENT_CALLBACK_DOMAINS=example.org');
    $f->check(AssistantSubscriptions::configured($store)===null,'Invalid origin never falls back to domains');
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
$destination = new AssistantCallback('https://events.example.org','example.org');
$dynamic = new AssistantCallback('','example.org, service.example.net');
$f->check($destination->trustedHost('https://events.example.org/path')==='events.example.org'
    && !$destination->trustedHost('https://sub.events.example.org/path')
    && !$destination->trustedHost('https://example.org/path'),'Explicit origin stays exact');
foreach (['example.org','eu.events.example.org','service.example.net'] as $host) {
    $f->check($dynamic->trustedHost('https://'.$host.'/mcp-events/callback_123?a=1&b=%2F')===$host,
        'Accept the provider domain and its subdomains');
}
foreach (['http://events.example.org/path','https://events.example.org@localhost/path',
    'https://127.0.0.1/path','https://events.example.org:8080/path','https://events.example.org/path#bad',
    'https://notexample.org/path','https://events.example.org.invalid/path','https://example.net/path',
    'https://user@events.example.org/path','https://events..example.org/path','https://events.example.org./path'] as $url) {
    $f->check(!$destination->trustedHost($url) && !$dynamic->trustedHost($url)
        && $destination->post($url,[],'')===[0,''] && $dynamic->post($url,[],'')===[0,''],
        'Invalid destination refused without connection');
}
$settings = \Sowapps\SoHub\Infrastructure\AssistantWakeSettings::load();
foreach (['','{}','[]','{','{"wrong":1}',json_encode(['leaseSeconds'=>'slow']+(array)$settings)] as $badPolicy) {
    try {
        \Sowapps\SoHub\Infrastructure\AssistantWakeSettings::parse($badPolicy);
        throw new RuntimeException('An invalid optional wake policy must fail');
    } catch (InvalidArgumentException) {}
}
$f->check($settings->retryDelay(2)===$settings->retrySeconds*2,'Second retry grows once');
try {
    new \Sowapps\SoHub\Infrastructure\AssistantWakeSettings(...(['leaseSeconds'=>$settings->callbackSeconds]+(array)$settings));
    throw new RuntimeException('An overlapping callback lease must fail');
} catch (InvalidArgumentException) {}
$testMaster = random_bytes(32);
$subscriptions = new AssistantSubscriptions($store,new AssistantNotification($receiver),$testMaster);
$queue = new AssistantWakeQueue($store,$subscriptions);
$eventRpc = static function ($access,$method,$params=[],?string $name=null, bool $configured=true) use ($f,$bearer,$store,$subscriptions) {
    $transport = new Transport($f->registry,$bearer,new McpSessions($store),[],$configured ? $subscriptions : null);
    $params['_meta'] = ['io.modelcontextprotocol/protocolVersion'=>'2026-07-28',
        'io.modelcontextprotocol/clientCapabilities'=>(object)[]];
    $response = $transport->handle(Request::create('/mcp','POST',server:[
        'HTTP_AUTHORIZATION'=>'Bearer '.$access,'CONTENT_TYPE'=>'application/json',
        'HTTP_ACCEPT'=>'application/json, text/event-stream','HTTP_MCP_PROTOCOL_VERSION'=>'2026-07-28',
        'HTTP_MCP_METHOD'=>$method,
        ...($name === null ? [] : ['HTTP_MCP_NAME'=>$name]),
    ],content:json_encode(['jsonrpc'=>'2.0','id'=>12,'method'=>$method,'params'=>$params],JSON_THROW_ON_ERROR)));
    return json_decode($response->getContent() ?: '{}',true,flags:JSON_THROW_ON_ERROR);
};
$f->check(isset($eventRpc($token,'server/discover')['result']['capabilities']['events']), 'Event compatibility is visible without authority');
$monitor = $redeem(['chat','events','peer']);
$access = $monitor['access_token'];
$subject = $f->registry->view($identify($access));
$f->check(isset($eventRpc($access,'server/discover')['result']['capabilities']['events']), 'Optional discovery');
$definition = $eventRpc($access,'events/list')['result']['events'][0];
$f->check($definition['inputSchema']['properties']['stream']['enum']===['personal','peer'],'Supported streams');
$f->check($eventRpc($token,'events/list')['result']['events'][0] === $definition, 'Event discovery ignores rights');
$disabled = $eventRpc($access,'events/list',configured:false)['error']['data'];
$f->check($disabled['reason']==='not_configured' && $disabled['owner']==='administrator','Lost service configuration');
$signing = random_bytes(32);
$subscription = ['name'=>'message.created','arguments'=>['stream'=>'personal'],'delivery'=>[
    'mode'=>'webhook','url'=>'https://events.example.org/fixture','secret'=>'whsec_'.base64_encode($signing)]];
$subscribe = fn ($params) => $eventRpc($access,'events/subscribe',$params);
$f->check($eventRpc($access,'events/list',[],'message.created')['error']['code']===-32020,
    'Discovery has no event name to mirror');
$f->check($eventRpc($access,'events/subscribe',$subscription,'other')['error']['code']===-32020
    && !$receiver->attempts, 'A conflicting event name stops before destination verification');
$f->check(isset($eventRpc($token,'events/subscribe',$subscription)['error']),'No unapproved subscriptions');
$f->check(isset($subscribe(['arguments'=>['stream'=>'other']]+$subscription)['error']),'Invalid filter refused');
$receiver->echo = false;
$f->check($subscribe($subscription)['error']['code']===-32015,'Invalid verification echo');
$receiver->echo = true;
$named = $eventRpc($access,'events/subscribe',$subscription,'message.created');
$f->check(isset($named['result']['id']), 'Matching event header permits subscription');
$accepted = $named['result'];
$f->check($subscribe($subscription)['result']['id']===$accepted['id'] && count($receiver->attempts)===2,
    'Refresh reuses verified destination');
$record = $f->sql('SELECT sealed FROM assistant_subscription WHERE id=?',[$accepted['id']])->fetchColumn();
$f->check(!str_contains($record,'fixture') && !str_contains($record,base64_encode($signing)),'Callback and key sealed');
$signal = $call(Operation::Send,$send($subject->source,'Private words'),202);
$owner = $f->sql('SELECT owner_id FROM assistant_consent WHERE id=?',[$subject->delegation])->fetchColumn();
$deadline = $f->sql('SELECT expires_at FROM access_context WHERE id=?',[$owner])->fetchColumn();
$f->sql('UPDATE access_context SET expires_at=clock_timestamp() WHERE id=?',[$owner]);
$queue->tick();
$f->check($latest()['collection']==='no observation','A wake check is not an inbox read');
$f->check($tool($access,Operation::Inbox,['scope'=>'all'])['items'][0]['message_id']===$signal['id'],
    'An assistant can collect accepted messages after natural browser expiry');
$f->sql('UPDATE access_context SET expires_at=? WHERE id=?',[$deadline,$owner]);
$f->check(count($receiver->attempts)===3,'Account wake survives natural expiry of its phone view');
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
// The provider misses renewal. No destination may be used during the gap.
$f->sql("UPDATE assistant_subscription SET expires_at=now() WHERE id=?",[$accepted['id']]);
$missed = $call(Operation::Send,$send($subject->source,'While disconnected'),202);
$queue->tick();
$f->check($latest()['wake']==='expired' && count($receiver->attempts)===3
    && $f->sql('SELECT sealed FROM assistant_subscription WHERE id=?',[$accepted['id']])->fetchColumn()==='',
    'Expired wake is visible without keeping the destination secret');
$receiver->echo = false;
$f->check(isset($subscribe($subscription)['error']) && $latest()['wake']==='expired','A late renewal needs a new challenge');
$receiver->echo = true;
$f->check($subscribe($subscription)['result']['id']===$accepted['id'],'Renew the same destination after a gap');
$queue->tick();
$queue->tick();
$f->check(count($receiver->attempts)===6
    && json_decode($receiver->attempts[5][1],true)['data']['message_id']===$missed['id'],
    'Only the missed message wakes the renewed subscription');
$both = $tool($access,Operation::Inbox,['scope'=>'all'])['items'];
$byMessage = array_column($both,null,'message_id');
$late = $byMessage[$missed['id']];
$tool($access,Operation::Receive,['expected_revision'=>$late['revision']]
    + $write('event.recovered',['delivery_id'=>$late['id']]));
$unread = $byMessage[$signal['id']];
$f->check($unread['message_id']===$signal['id'], 'Webhook acceptance does not acknowledge the message');
$tool($access,Operation::Receive,['expected_revision'=>$unread['revision']]
    + $write('event.accept',['delivery_id'=>$unread['id']]));
$f->check(!$tool($access,Operation::Inbox,['scope'=>'all'])['items'],'Only explicit receipt consumes the delivery');
$record = $f->sql('SELECT sealed FROM assistant_subscription WHERE id=?',[$accepted['id']])->fetchColumn();
$leased = ['id'=>$accepted['id'],'sealed'=>$record,'context'=>$subject->id,
    'message_id'=>$signal['id'],'occurred'=>$event['timestamp']];
$f->check($subscriptions->send($leased)===0 && count($receiver->attempts)===6,
    'A receipt arriving before dispatch cancels the outstanding personal callback');
$expireTrial($signal['id']);
$expireTrial($missed['id']);
$f->check($latest()['latest']==='receipt recorded' && count($both)===2,'Deadline preserves an explicit receipt');
$f->sql('UPDATE assistant_channel SET events_allowed=false WHERE consent_id=?',[$subject->delegation]);
$f->check($subscriptions->send($leased)===0 && count($receiver->attempts)===6,
    'Event withdrawal between claim and dispatch blocks the leased callback');
$f->sql('UPDATE assistant_channel SET events_allowed=true WHERE consent_id=?',[$subject->delegation]);
$stop = $subscription;
unset($stop['delivery']['secret']);
$f->check($eventRpc($access,'events/unsubscribe',$stop,'other')['error']['code']===-32020,
    'A conflicting event name cannot cancel a subscription');
foreach (['=?base64?'.base64_encode('message.created').'?=',null] as $name) {
    $f->check(isset($eventRpc($access,'events/unsubscribe',$stop,$name)['result']),'Idempotent removal');
}
$call(Operation::Send,$send($subject->source,'Recover later'),202);
$queue->tick();
$f->check(count($receiver->attempts)===6 && count($tool($access,Operation::Inbox,['scope'=>'all'])['items'])===1,
    'No subscription required for recovery');
$expireTrial($call(Operation::Send,$send($subject->source,'No receipt'),202)['id']);
$f->check($latest()['latest']==='expired','Report an elapsed deadline on an unanswered message');
require __DIR__.'/assistant-event-peers.php';
