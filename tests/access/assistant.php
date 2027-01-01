<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Http\AccountSite;
use Sowapps\SoHub\Identity\{AssistantRegistration, Issuer};
use Sowapps\SoHub\Infrastructure\{BearerIdentity, Database};
use Sowapps\SoHub\Protocol\{Fault, Operation};
use Symfony\Component\HttpFoundation\Request;

// An isolated installation, phone login and registered agent. No provider or operator credentials.
$store = new Database($db);
$org = $f->id('home');
$grant('phone', Operation::Inbox);
$grant('phone', Operation::Receive);
$phone = $f->id('phone.point');
// This scenario uses the actual web inbox instead of the fixture's second host.
$f->sql('UPDATE host_binding SET revoked_at=now() WHERE context_id=?', [$f->id('mobile-link')]);
$actor = $f->id('person');
$login = bin2hex(random_bytes(24));
$session = $f->id('login');
$f->sql("INSERT INTO account (actor_id, email, name, password_hash) VALUES (?, 'alex@example.org','Alex','disabled')", [$actor]);
$f->sql('INSERT INTO login_session (id,digest,actor_id,deadline) VALUES (?,?,?,?)',
    [$session, hash('sha256', $login), $actor, $until]);
$device = bin2hex(random_bytes(32));
$f->sql('INSERT INTO web_login VALUES (?,?,?,?)', [hash('sha256','test'), $session, $f->id('phone'), hash('sha256',$device)]);
$agent = $call(Operation::Register, ['name'=>'Test peer', 'valid_until'=>$until, 'sharing'=>true,
    'outbound'=>true, 'thread_key'=>hash('sha256','test'), 'instance'=>$f->id('test.agent')], bearer:$key);
$peer = $agent['contact_point_id'];
$registration = new AssistantRegistration($store);
$callback = 'https://chatgpt.com/connector/oauth/fixture';
$deny = static function (callable $fn) use ($f) {
    try {
        $fn();
        throw new RuntimeException('Request accepted unexpectedly');
    } catch (Fault $fault) {
        $f->check(in_array($fault->status,[400,403,404],true), 'Denied without disclosing other data');
    }
};
$deny(fn () => $registration->register($callback.'.example.org', $org, $phone, $peer));
$deny(fn () => $registration->register($callback, $org, $f->id('other.point'), $peer));
$deny(fn () => $registration->register($callback, $f->id('away'), $phone, $peer));
$client = $registration->register($callback, $org, $phone, $peer);
$diagnostic = new \Sowapps\SoHub\Infrastructure\AssistantDiagnostic($store);
$latest = fn () => $diagnostic->inspect($client)['grants'][0];
$f->check(!$diagnostic->inspect($org)['registered'] && $latest()['connection']==='awaiting consent',
    'No false grant from a registration or unrelated identifier');
$deny(fn () => $registration->offer($client, $f->id('second')));
$resource = 'https://mcp.example.org/mcp';
openssl_pkey_export(openssl_pkey_new(['private_key_bits'=>2048]), $pem);
$issuer = new Issuer($store, 'https://account.example.org', $pem, $resource);
$site = new AccountSite($store, $issuer);
$verifier = Issuer::encode(random_bytes(32));
$form = ['client_id'=>$client,'redirect_uri'=>$callback,'response_type'=>'code','scope'=>'mcp',
    'code_challenge_method'=>'S256','code_challenge'=>Issuer::encode(hash('sha256',$verifier,true)),
    'resource'=>$resource,'state'=>'one'];
$url = '/authorize?'.http_build_query($form);
$page = $site->handle(Request::create($url, cookies:['__Host-account'=>$login]))->getContent();
$f->check(str_contains($page,'Test peer') && str_contains($page,'value="chat"')
    && !str_contains($page,'value="devices"') && !str_contains($page,' checked'), 'Explicit scoped consent');
foreach ([['contacts'],['chat','devices'],['peer'],[]] as $choice) {
    $deny(fn () => $issuer->authorize($login,$form,$org,$choice));
}
$deny(fn () => $issuer->authorize($login,$form,$f->id('away'),['chat']));
$redeem = static function (array $tools) use ($issuer,$form,$org,$login,$client,$callback,$resource,$verifier) {
    $code = $issuer->authorize($login,$form,$org,$tools);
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
$f->check($tools===array_map(fn ($op)=>$op->tool(),[Operation::Send,Operation::History,Operation::Message,
    Operation::Inbox,Operation::Receive,Operation::Peers,Operation::PeerSend]),'Only explicitly selected operations');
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
    'latest'=>'reply recorded'],'Report only fixed status labels');
$expireTrial = fn ($key) => $f->sql("UPDATE message SET expires_at=now()-interval '1 second' WHERE id=?",[$key]);
$expireTrial($first['id']);
$f->check($latest()['latest']==='reply recorded','Deadline preserves a recorded reply');
$f->sql('UPDATE message SET expires_at=? WHERE id=?',[$until,$first['id']]);
$f->check($call(Operation::Inbox,['contact_point_id'=>$cloud->source])['items'][0]['text']==='Reply', 'Phone receives answer');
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
$f->check(count($notes)===2 && $notes[1]['in_reply_to']===$note['id'], 'Peer answer correlated');
$f->check($rpc($token,Operation::Send,$write('bad.chat.parent',
    ['content'=>$content('Wrong'),'in_reply_to'=>$agentReply['id']]))['isError'],'No peer parent in phone chat');
$f->check(count($tool($token,Operation::History)['items'])===2,'No peer entries in personal history');
$f->check(count($f->registry->dialogues($f->id('phone'))['items'])===1,'Owner can inspect the grant');

$textSchema = $rpc($token)['tools'][0]['inputSchema']['properties']['input']['properties']['content'];
$f->check(array_keys($textSchema['properties'])===['type','version','text'],'Only plain text advertised');
$stored = $f->registry->view($id)->operations;
$f->sql("INSERT INTO allowed_operation VALUES (?, 'devices.list', 1)",[$id]);
$f->check($f->registry->view($id)->operations===$stored,'A stored unrelated operation cannot widen the group');
$f->sql("DELETE FROM allowed_operation WHERE context_id=? AND operation='messages.get'",[$id]);
$f->check(!in_array(Operation::Message,$f->registry->visible($id),true),'A group never implicitly adds a missing right');
require __DIR__.'/assistant-recovery.php';
require __DIR__.'/assistant-events.php';
require __DIR__.'/assistant-incidents.php';
require __DIR__.'/assistant-withdrawal.php';
