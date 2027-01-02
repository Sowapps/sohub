<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Infrastructure\BearerIdentity;
use Sowapps\SoHub\Protocol\Operation;
use Symfony\Component\HttpFoundation\Request;

$resource = 'https://mcp.example.org/mcp';
$issuerOrigin = 'https://account.example.org';
require dirname(__DIR__).'/assistant-journey/setup.php';

$redeem = static function (array $tools) use ($issuer,$form,$org,$login,$client,$callback,$resource,$verifier,$peer) {
    $code = $issuer->authorize($login,$form,$org,$tools,$peer);
    return $issuer->exchange(['client_id'=>$client,'redirect_uri'=>$callback,'grant_type'=>'authorization_code',
        'resource'=>$resource,'code'=>$code,'code_verifier'=>$verifier]);
};
$bearer = new BearerIdentity($store, $resource);
$identify = static fn ($value) => $bearer->authenticate(Request::create('/mcp',
    server:['HTTP_AUTHORIZATION'=>'Bearer '.$value]),'mcp');
$personal = $redeem(['chat']);
$id = $identify($personal['access_token']);
$context = $f->registry->view($id);
$f->check($context->represented === $actor && $context->actor !== $actor && $context->organization === $org
    && $context->source && !$context->administrator && !$context->canChooseTiming(), 'Independent assistant identity');
$f->check($context->operations === [Operation::Send, Operation::History, Operation::Message, Operation::Inbox,
    Operation::Receive], 'No implicit peer or directory access');
$deny(fn () => $f->registry->call($id, Operation::Devices, (object) []));
$deny(fn () => $f->registry->call($id, Operation::Peers, (object) []));
$deny(fn () => $f->registry->dialogues($id));
require __DIR__.'/assistant-permission.php';
require __DIR__.'/assistant-settings.php';
require __DIR__.'/assistant-multiple.php';

$pair = $redeem(['chat','peer']);
$token = $pair['access_token'];
$cloudId = $identify($token);
$cloud = $f->registry->view($cloudId);
$transport = static fn () => new \Sowapps\SoHub\Http\Mcp\Transport($f->registry, $bearer,
    new \Sowapps\SoHub\Infrastructure\McpSessions($store), []);
$rpc = static function (string $token, ?Operation $op=null, array $input=[], int $status=200) use ($transport,$f) {
    $method = $op ? 'tools/call' : 'tools/list';
    $meta = ['io.modelcontextprotocol/protocolVersion'=>'2026-07-28','io.modelcontextprotocol/clientCapabilities'=>(object)[]];
    $headers = ['HTTP_AUTHORIZATION'=>'Bearer '.$token, 'CONTENT_TYPE'=>'application/json',
        'HTTP_ACCEPT'=>'application/json, text/event-stream', 'HTTP_MCP_PROTOCOL_VERSION'=>'2026-07-28',
        'HTTP_MCP_METHOD'=>$method];
    $params = ['_meta'=>$meta];
    if ($op) {
        $headers['HTTP_MCP_NAME'] = $op->tool();
        $params += ['name'=>$op->tool(),'arguments'=>(object)$input];
    }
    $response = $transport()->handle(Request::create('/mcp','POST',server:$headers,
        content:json_encode(['jsonrpc'=>'2.0','id'=>1,'method'=>$method,'params'=>$params],JSON_THROW_ON_ERROR)));
    $f->check($response->getStatusCode()===$status, 'Assistant RPC '.$method.' returned '.$response->getStatusCode());
    return json_decode($response->getContent() ?: '{}',true,flags:JSON_THROW_ON_ERROR)['result'] ?? [];
};
$tools = array_column($rpc($token)['tools'],'name');
$f->check($rpc($personal['access_token'])['tools'] === $rpc($token)['tools']
    && in_array('sohub_1_features_list_v1',$tools,true)
    && !in_array(Operation::Devices->tool(),$tools,true), 'Compatible tools independent of grant');
$tool = static function ($token,$op,$args=[]) use ($rpc) {
    $result = $rpc($token,$op,$args);
    if (!isset($result['structuredContent']['result'])) throw new RuntimeException('Unexpected tool failure '.$op->value);
    return $result['structuredContent']['result'];
};
$find = $call(Operation::Contacts, ['contact_point_id'=>$cloud->source,'sessions'=>'continuous']);
$f->check($find['items'][0]['name']==='ChatGPT', 'Dedicated phone contact visible after exchange');
$thread = $tool($token, Operation::Peers)['items'][0];
$f->check($thread['peer_id']===$peer, 'One exact peer');
$dialogue = $thread['id'];
$write = fn ($key,$input)=>['request_id'=>$f->id($key),'expires_at'=>$until,'input'=>$input];
require __DIR__.'/assistant-projects.php';
require __DIR__.'/assistant-peer.php';
$content = fn ($text)=>['type'=>'text','version'=>1,'text'=>$text];
$send = fn ($to,$text)=>['target'=>['kind'=>'contact_point','id'=>$to],'content'=>$content($text)];
$first = $call(Operation::Send,$send($cloud->source,'Phone only'),202);
$pending = $tool($token,Operation::Inbox,['scope'=>'all'])['items'];
$f->check(count($pending)===1 && $pending[0]['message_id']===$first['id'], 'Pending phone message');
$answer = $write('chat.answer',['content'=>$content('Reply'),'in_reply_to'=>$first['id']]);
$f->check($rpc($token,Operation::Send,$answer)['isError'], 'A pending parent needs receipt');
$receipt = ['expected_revision'=>$pending[0]['revision']] + $write('chat.receipt',['delivery_id'=>$pending[0]['id']]);
$tool($token,Operation::Receive,$receipt);
$reply = $tool($token,Operation::Send,$answer);
$f->check($reply['in_reply_to']===$first['id'], 'Exact parent');
$f->check($latest()===['connection'=>'MCP authenticated','peer'=>'granted','wake'=>'not selected',
    'latest'=>'reply recorded','collection'=>'inbox requested','returned'=>'awaiting client receipt',
    'peer_wake'=>'no subscription','peer_collection'=>'no incoming message',
    'peer_exchange'=>'no reply observed','peer_returned'=>'unconfirmed'],'Report only fixed status labels');
$expireTrial = fn ($key) => $f->sql("UPDATE message SET expires_at=now()-interval '1 second' WHERE id=?",[$key]);
$expireTrial($first['id']);
$f->check($latest()['latest']==='reply recorded','Deadline preserves a recorded reply');
$f->sql('UPDATE message SET expires_at=? WHERE id=?',[$until,$first['id']]);
$f->check($call(Operation::Inbox,['contact_point_id'=>$cloud->source])['items'][0]['text']==='Reply', 'Phone receives answer');
$tool($token,Operation::Send,$answer);
require __DIR__.'/assistant-late.php';
$f->check($latest()['latest']==='reply recorded','Same request still has one correlated reply');
$f->check($rpc($token,Operation::Send,$write('bypass',$send($peer,'GO')))['isError'], 'No direct send to agent');
$peerWrite = $write('to.peer',['dialogue_id'=>$dialogue,'text'=>'GO']);
$note = $tool($token,Operation::PeerSend,$peerWrite);
$seen = $tool($agent['credential'],Operation::Peers,['dialogue_id'=>$dialogue])['messages'];
$f->check(count($seen)===1 && $seen[0]['text']==='GO' && $seen[0]['source_id']===$cloud->source,
    'Agent sees only an attributed note in its dedicated thread');
$bad = $write('bad.parent',['dialogue_id'=>$dialogue,'text'=>'Wrong','in_reply_to'=>$first['id']]);
$f->check($rpc($token,Operation::PeerSend,$bad)['isError'], 'Phone cannot parent a peer answer');
$agentReply = $tool($agent['credential'],Operation::PeerSend,
    $write('from.peer',['dialogue_id'=>$dialogue,'text'=>'Peer only','in_reply_to'=>$note['id']]));
$notes = $tool($token,Operation::Peers,['dialogue_id'=>$dialogue])['messages'];
$f->check($latest()['peer_collection']==='no request observed','Listing the thread is not an explicit receipt');
$f->check(count($notes)===2 && $notes[1]['in_reply_to']===$note['id'], 'Peer answer correlated');
$sentBack = $tool($token,Operation::PeerSend,$write('ack.peer',[
    'dialogue_id'=>$dialogue,'text'=>'Follow-up','in_reply_to'=>$agentReply['id']]));
$proof = $latest();
$f->check($proof['peer_collection']==='no request observed' && $proof['peer_exchange']==='reply recorded'
    && $proof['peer_returned']==='no request observed','A linked reply never manufactures lookup evidence');
$receiptQuery = ['dialogue_id'=>$dialogue,'receipts'=>true];
$tool($token,Operation::Peers,$receiptQuery+['message_id'=>$agentReply['id']]);
$tool($agent['credential'],Operation::Peers,$receiptQuery+['message_id'=>$sentBack['id']]);
$f->check($latest()['peer_collection']==='entry requested' && $latest()['peer_returned']==='entry requested',
    'Exact requests are recorded separately on both sides');
$f->check($rpc($token,Operation::Send,$write('bad.chat.parent',
    ['content'=>$content('Wrong'),'in_reply_to'=>$agentReply['id']]))['isError'],'No peer parent in phone chat');
$f->check(count($tool($token,Operation::History)['items'])===2,'No peer entries in personal history');
$tool($token,Operation::Send,$write('distinct.reply',['content'=>$content('Follow-up'),'in_reply_to'=>$first['id']]));
$f->check($latest()['latest']==='multiple replies','A separate follow-up cannot count as a unique answer');
$f->check(count($f->registry->dialogues($f->id('phone'))['items'])===1,'Owner can inspect the grant');

$textSchema = $rpc($token)['tools'][0]['inputSchema']['properties']['input']['properties']['content'];
$f->check(isset($textSchema['properties']['form']) && !isset($textSchema['properties']['documents']),'Form discoverable independently of rights');
$stored = $f->registry->view($id)->operations;
$f->sql("INSERT INTO allowed_operation VALUES (?, 'devices.list', 1)",[$id]);
$f->check($f->registry->view($id)->operations===$stored,'A stored unrelated operation cannot widen the group');
$f->sql("DELETE FROM allowed_operation WHERE context_id=? AND operation='messages.get'",[$id]);
$f->check(!in_array(Operation::Message,$f->registry->visible($id),true),'A group never implicitly adds a missing right');
require __DIR__.'/assistant-forms.php';
require __DIR__.'/assistant-document.php';
require __DIR__.'/assistant-recovery.php';
require __DIR__.'/assistant-events.php';
require __DIR__.'/assistant-incidents.php';
require __DIR__.'/assistant-withdrawal.php';
