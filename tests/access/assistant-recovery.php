<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Identity\Browser;
use Sowapps\SoHub\Protocol\Operation;
use Symfony\Component\HttpFoundation\Request;

// Each call creates a new MCP transport. Lose the response after commit at each write boundary.
$f->check($tool($token, Operation::Receive, $receipt)['id']===$pending[0]['id'], 'Same receipt after response loss');
$f->check($tool($token, Operation::Inbox, ['scope'=>'all'])['items']===[], 'Acknowledged item stays consumed');
$f->check($tool($token, Operation::Send, $answer)['id']===$reply['id'], 'One answer after lost reply');
$f->check($tool($token, Operation::Message, ['original_request_id'=>$answer['request_id']])['id']===$reply['id'],
    'Recover by original intent');
$changed = $answer;
$changed['input']['content']['text'] = 'Changed answer';
$f->check($rpc($token,Operation::Send,$changed)['isError'], 'No intent change with same request');
$f->check($tool($token,Operation::PeerSend,$peerWrite)['id']===$note['id'], 'One peer note after retry');
$f->check(array_column($tool($token,Operation::Peers,['dialogue_id'=>$dialogue])['messages'],'id')
    ===[$note['id'],$agentReply['id'],$sentBack['id']],'No extra notes');
$backlog = [];
for ($i=0; $i<21; ++$i) $backlog[] = $call(Operation::Send,$send($cloud->source,"Waiting $i"),202)['id'];
$read = static fn () => $tool($token, Operation::Inbox, ['scope'=>'all'])['items'];
$batch = $read();
$f->check(array_column($batch,'message_id')===array_slice($backlog,0,20) && $batch===$read(),
    'A restart before acknowledgement keeps the oldest page intact');
$one = $batch[0];
$accept = ['expected_revision'=>$one['revision']] + $write('read.oldest',['delivery_id'=>$one['id']]);
$tool($token,Operation::Receive,$accept);
$f->check(array_column($read(),'message_id')===array_slice($backlog,1),'The next page advances by exactly one');
$f->check($tool($token, Operation::Message, ['message_id'=>$one['message_id']])['content']['text']==='Waiting 0',
    'Reopen acknowledged content after interruption before answering');
$f->check($tool($personal['access_token'], Operation::Inbox, ['scope'=>'all'])['items']===[],
    'A separate consent does not inherit outstanding messages');

// Recreate a web view with the original device cookie, then try the same login from another browser.
$hub = $f->id('phone.client');
$f->sql("INSERT INTO relying_party VALUES (?, 'SoHub', ?, 'hub', true)", [$hub,$origin.'/callback']);
$f->sql('INSERT INTO app_permission VALUES (?,?)',[$actor,$hub]);
$browser = new Browser($store,$issuer,$origin,$hub);
$resume = static function (string $cookie) use ($browser,$issuer,$org,$login) {
    $start = $browser->start();
    parse_str(parse_url($start->getTargetUrl(),PHP_URL_QUERY),$query);
    $code = $issuer->authorize($login,$query,$org);
    $finish = $browser->finish(Request::create($query['redirect_uri'],'GET',['code'=>$code,'state'=>$query['state']],
        ['__Host-flow'=>$start->headers->getCookies()[0]->getValue(),'__Host-sohub-device'=>$cookie]));
    return $browser->authenticate(Request::create('/',cookies:[Browser::COOKIE=>$finish->headers->getCookies()[0]->getValue()]),'web');
};
$hasContact = fn ($view) => $f->sql('SELECT 1 FROM allowed_contact WHERE context_id=? AND contact_id=?',
    [$view,$cloud->source])->fetchColumn();
$f->check((bool)$hasContact($resume($device)), 'Same phone restores the cloud conversation');
$f->check(!$hasContact($resume(bin2hex(random_bytes(32)))), 'No grants copied across browsers');

$longText = str_repeat('é',8000);
$longIds = [];
for ($i=0; $i<5; ++$i) $longIds[] = $call(Operation::Send,$send($context->source,$longText),202)['id'];
$large = $tool($personal['access_token'],Operation::Inbox,['scope'=>'all'])['items'];
$f->check(count($large)>0 && count($large)<5 && $large[0]['text']===$longText, 'Large items remain whole');
foreach ($large as $item) {
    $tool($personal['access_token'],Operation::Receive,['expected_revision'=>$item['revision']]
        + $write('receive.'.$item['id'],['delivery_id'=>$item['id']]));
}
$f->check($tool($personal['access_token'],Operation::Inbox,['scope'=>'all'])['items'][0]['message_id']===$longIds[count($large)],
    'Size boundary does not skip an item');
$largeAnswers = [];
for ($i=0; $i<5; ++$i) {
    $largeAnswers[] = $tool($token, Operation::Send, $write('long.'.$i,$send($phone,$longText)))['id'];
}
$history = $tool($token,Operation::History);
$f->check(count($history['items'])<5 && isset($history['next_cursor']), 'Short history page keeps its cursor');
$more = $tool($token,Operation::History,['cursor'=>$history['next_cursor']]);
$f->check($more['items'][0]['id']===array_reverse($largeAnswers)[count($history['items'])], 'No history gap at byte limit');
