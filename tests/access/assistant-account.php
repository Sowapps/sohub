<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Identity\Accounts;
use Sowapps\SoHub\Protocol\Operation;
use Symfony\Component\HttpFoundation\Request;

// Approve from an account sign-in that has never opened the application.
$pc = bin2hex(random_bytes(24));
$pcSession = $f->id('pc.login');
$f->sql('INSERT INTO login_session (id,digest,actor_id,deadline) VALUES (?,?,?,?)',
    [$pcSession,hash('sha256',$pc),$actor,$until]);
$exchangeChat = static fn ($code) => $issuer->exchange(['client_id'=>$client,'redirect_uri'=>$callback,
    'grant_type'=>'authorization_code','resource'=>$resource,'code'=>$code,'code_verifier'=>$verifier]);
$refreshChat = static fn ($tokens) => $issuer->exchange(['client_id'=>$client,'resource'=>$resource,
    'grant_type'=>'refresh_token','refresh_token'=>$tokens['refresh_token']]);

// Even if consent began with a live peer, closing it before redemption must
// neither enable the peer nor silently convert that choice to a personal grant.
$withPeer = $issuer->authorize($pc,$form,$org,['chat','peer'],$peer);
$call(Operation::End,['instance'=>$f->id('test.agent'),'contact_point_id'=>$peer],bearer:$key);
$deny(fn () => $exchangeChat($withPeer));
$deny(fn () => $issuer->authorize($pc,$form,$org,['chat','peer'],$peer));
$f->check($registration->offer($client,$actor)['peer_name']===null,'Retired peer is not offered');
$personalForm = $site->handle(Request::create('/authorize?'.http_build_query($form),
    cookies:['__Host-account'=>$pc]));
$f->check($personalForm->getStatusCode()===200 && str_contains($personalForm->getContent(),'value="chat"')
    && !str_contains($personalForm->getContent(),'value="peer"'),'No retired peer on the account form');
$deny(fn () => $issuer->authorize($pc,$form,$f->id('away'),['chat']));

// Simulate a pre-migration grant by leaving the new column empty.
$old = $redeem(['chat']);
$oldId = $identify($old['access_token']);
$f->sql('UPDATE assistant_consent SET account_login_id=NULL WHERE context_id=?',[$oldId]);
$f->sql("UPDATE access_context SET expires_at=now()-interval '1 second' WHERE source_id=? AND actor_id=?",[$phone,$actor]);
$deny(fn () => $refreshChat($old));
$deny(fn () => $f->registry->view($oldId));
$deny(fn () => $f->registry->view($f->id('phone')));

$postChat = static fn ($view,$tools=['chat']) => $site->handle(Request::create('/authorize?'.http_build_query($form),'POST',
    ['action'=>'allow','account_view'=>$view,'organization'=>$org,'tools'=>$tools,'declared_name'=>'Foxie'],
    ['__Host-account'=>$pc],server:['HTTP_ORIGIN'=>$issuer->origin]));
$f->check($postChat($session)->getStatusCode()===403,'Other login of same person cannot submit the consent form');
$forged = $postChat($pcSession,['chat','peer']);
$f->check($forged->getStatusCode()===403 && json_decode($forged->getContent(),true)===['error'=>'invalid_request'],
    'Correct account cannot submit the retired peer through the consent endpoint');
$response = $postChat($pcSession);
$f->check($response->getStatusCode()===303,'PC approves the personal thread while the phone sleeps');
parse_str(parse_url($response->headers->get('Location'),PHP_URL_QUERY),$redirect);
$approved = $exchangeChat($redirect['code']);
$authorizedId = $identify($approved['access_token']);
$authorized = $f->registry->view($authorizedId);
$f->check($authorized->represented===$actor && $authorized->organization===$org
    && !in_array(Operation::Peers,$authorized->operations,true),'No peer right after personal approval');
$boundTo = static fn ($view) => $f->sql('SELECT 1 FROM allowed_contact WHERE context_id=? AND contact_id=?',
    [$view,$authorized->source])->fetchColumn();
$restored = $resume($device);
$otherView = $resume(bin2hex(random_bytes(32)));
$f->check($boundTo($restored) && !$boundTo($otherView),
    'Same thread on the registered phone only');
$secondPhone = $f->id('another.phone');
$secondPoint = $f->id('another.point');
$f->sql("INSERT INTO device (id,organization_id,owner_id,name) VALUES (?,?,?,'Other phone')",[$secondPhone,$org,$actor]);
$f->sql("INSERT INTO contact_point (id,organization_id,actor_id,device_id,name) VALUES (?,?,?,?,'Other phone')",
    [$secondPoint,$org,$actor,$secondPhone]);
$f->sql("UPDATE access_context SET source_id=?,channel='phone' WHERE id=?",[$secondPoint,$otherView]);
$f->sql('INSERT INTO allowed_device VALUES (?,?,?)',[$org,$otherView,$secondPhone]);
$registration->restore($otherView);
$f->check(!$boundTo($otherView),'Same person on a second paired phone cannot inherit the first thread');
$replaceLogin = static fn ($value) => $f->sql('UPDATE app_grant SET login_id=? WHERE consent_id=?',
    [$value,$authorized->delegation]);
$replaceLogin($session);
$f->check(!$identify($approved['access_token']),'A grant cannot be moved to another login of the same account');
$deny(fn () => $refreshChat($approved));
$replaceLogin($pcSession);
$logoutTest = $exchangeChat($issuer->authorize($pc,$form,$org,['chat'],declaredName:'Foxie'));
require __DIR__.'/assistant-identity.php';
$secondApproval = $issuer->authorize($pc,$form,$org,['chat']);
$f->sql("UPDATE login_session SET deadline=now()-interval '1 second' WHERE id=?",[$pcSession]);
$deny(fn () => $exchangeChat($secondApproval));
$deny(fn () => $issuer->authorize($pc,$form,$org,['chat']));
$f->sql("UPDATE access_context SET expires_at=now()+interval '1 hour' WHERE id=?",[$authorizedId]);
$continued = $refreshChat($approved);
$f->check($contactName($authorized->source)==='ChatGPT · Atlas'
    && $f->registry->view($identify($continued['access_token']))->source===$authorized->source,
    'Rotation preserves the same named connection');
$f->check($identify($continued['access_token'])===$authorizedId
    && $f->sql("SELECT expires_at>now()+interval '29 days' FROM access_context WHERE id=?",[$authorizedId])->fetchColumn(),
    'Rotation extends only the durable connection');
$deny(fn () => (new Accounts($store))->person($pc));
$deny(fn () => $f->registry->view($f->id('phone')));
$f->check($tool($continued['access_token'],Operation::Inbox,['scope'=>'all'])['items']===[],
    'Reconnection never exposes messages from another grant');
$f->sql("DELETE FROM allowed_operation WHERE operation='messages.get' AND context_id=(
    SELECT owner_id FROM assistant_consent WHERE id=?)",[$authorized->delegation]);
$f->check(!in_array(Operation::Message,$f->registry->visible($authorizedId),true),
    'The expired phone view still limits the assistant to remaining owner rights');

// No re-sign-in or refresh may recreate a withdrawn conversation.
$credentials->withdraw($login,$authorized->delegation);
$deny(fn () => (new \Sowapps\SoHub\Identity\AssistantLabel($store))->rename($login,$authorized->delegation,'Again'));
$f->check($identify($logoutTest['access_token'])===$otherAssistant->id,
    'Withdrawing one connection preserves another for the same person');
$deny(fn () => $refreshChat($continued));
$f->check(!$identify($continued['access_token']) && !$boundTo($resume($device)), 'Withdrawal survives phone re-entry');
$fresh = $redeem(['chat']);
$freshContext = $f->registry->view($identify($fresh['access_token']));
$f->check($freshContext->source!==$authorized->source && $f->sql('SELECT 1 FROM allowed_contact
    WHERE context_id=? AND contact_id=?',[$restored,$freshContext->source])->fetchColumn(),
    'Fresh consent reaches already authorized phone views in a new thread');
(new Accounts($store))->logout($login,$pcSession);
$f->check(!$identify($logoutTest['access_token']) && $identify($fresh['access_token'])===$freshContext->id,
    'Explicit sign-out of the consenting PC closes only its grant');
$deny(fn () => $refreshChat($logoutTest));
