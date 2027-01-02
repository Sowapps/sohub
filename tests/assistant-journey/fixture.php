<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Http\AccountSite;
use Sowapps\SoHub\Http\Mcp\Transport;
use Sowapps\SoHub\Infrastructure\{BearerIdentity, McpSessions};
use Sowapps\SoHub\Protocol\Operation;
use Symfony\Component\HttpFoundation\Request;

// Use the same handlers as the two HTTP hosts, without listening on either port.
function dispatchAssistantRequest(array $request, AccountSite $site, Transport $mcp): array
{
    ['path'=>$path, 'headers'=>$headers, 'body'=>$body] = $request;
    $server = [];
    foreach ($headers as $key => $value) {
        $field = strtoupper(str_replace('-', '_', $key));
        $server[$field === 'CONTENT_TYPE' ? $field : 'HTTP_'.$field] = $value;
    }
    $parameters = [];
    if ($path !== '/mcp') parse_str($body, $parameters);
    $input = Request::create($path, 'POST', $parameters, server:$server, content:$body);
    $handler = match ($path) {
        '/token', '/revoke' => $site,
        '/mcp' => $mcp,
    };
    $response = $handler->handle($input);
    return [$response->getStatusCode(), $response->headers->get('Content-Type'), $response->getContent()];
}

function fixtureReply(mixed $value): void
{
    echo json_encode($value, JSON_THROW_ON_ERROR), "\n";
}

[$resource, $issuerOrigin] = json_decode(fgets(STDIN), true, flags:JSON_THROW_ON_ERROR);
require __DIR__.'/setup.php';
$bearer = new BearerIdentity($store, $resource);

// Populate the other organization. Reading an empty history alone would
// otherwise pass even if the access filter had disappeared.
$foreignTarget = $f->id('foreign-target');
$f->sql('INSERT INTO contact_point (id, organization_id, device_id, actor_id, instance_id, name, capabilities)
    SELECT ?, organization_id, device_id, actor_id, ?, name, capabilities FROM contact_point WHERE id=?',
    [$foreignTarget, $f->id('foreign-instance'), $f->id('outsider.point')]);
$f->sql('INSERT INTO allowed_contact VALUES (?, ?, ?)', [$f->id('away'), $f->id('outsider'), $foreignTarget]);
$foreignWrite = $f->write('foreign-request', 'Private to the other organization');
$foreignWrite['input']['target']['id'] = $foreignTarget;
$foreignMessage = $f->api('outsider', Operation::Send->value, 202, $foreignWrite)['result']['id'];

$names = ['Features'=>\Sowapps\SoHub\Http\Mcp\Tools::FEATURES];
foreach ([Operation::Send, Operation::History, Operation::Message, Operation::Inbox, Operation::Receive,
    Operation::Peers, Operation::PeerSend, Operation::Projects, Operation::ProjectTrial, Operation::Document,
    Operation::Resolve] as $operation) {
    $names[$operation->name] = $operation->tool();
}
fixtureReply([
    'client_id'=>$client, 'redirect_uri'=>$callback, 'verifier'=>$verifier, 'until'=>$until, 'tools'=>$names,
    'foreign'=>$foreignTarget, 'foreign_message'=>$foreignMessage, 'peer'=>$peer,
]);

while (($line = fgets(STDIN)) !== false) {
    $command = json_decode($line, true, flags:JSON_THROW_ON_ERROR);
    switch ($command['action']) {
        case 'consent':
            fixtureReply($issuer->authorize($login, $form, $org, $command['groups'], $peer));
            break;
        case 'post':
            $transport = new Transport($f->registry, $bearer, new McpSessions($store), []);
            fixtureReply(dispatchAssistantRequest($command, $site, $transport));
            break;
        case 'phone-send':
            $contacts = $call(Operation::Contacts, ['query'=>'ChatGPT', 'sessions'=>'continuous'])['items'];
            $f->check(count($contacts) === 1 && $contacts[0]['name'] === 'ChatGPT', 'One assistant on the phone');
            $target = $contacts[0]['id'];
            fixtureReply($call(Operation::Send, [
                'target'=>['kind'=>'contact_point', 'id'=>$target],
                'content'=>['type'=>'text', 'version'=>1, 'text'=>$command['text']],
            ], 202)['id']);
            break;
        case 'phone-inbox':
            fixtureReply($call(Operation::Inbox, ['contact_point_id'=>$target])['items']);
            break;
        case 'phone-history':
            fixtureReply($call(Operation::History, [
                'contact_point_id'=>$target, 'sessions'=>'continuous', 'message_id'=>$command['message_id'],
            ])['items']);
            break;
        case 'phone-receive':
            // Presentation belongs to the web client. The assistant never
            // supplies it, and an inbox lookup cannot substitute for it.
            fixtureReply($call(Operation::Receive, [
                'delivery_id'=>$command['delivery_id'], 'presentation'=>$command['presentation'],
            ], $command['expected_status'], revision:$command['revision']));
            break;
        default:
            throw new RuntimeException('Unexpected fixture command');
    }
}
