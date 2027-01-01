<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Protocol\Operation;
use Symfony\Component\HttpFoundation\Request;

$otherAssistant = $f->registry->view($identify($logoutTest['access_token']));
$contactName = static fn ($contact) => $f->sql('SELECT name FROM contact_point WHERE id=?',[$contact])->fetchColumn();
$f->check($authorized->source!==$otherAssistant->source && $authorized->delegation!==$otherAssistant->delegation
    && $contactName($authorized->source)==='ChatGPT · Foxie' && $contactName($otherAssistant->source)==='ChatGPT · Foxie',
    'Identical labels on the same account preserve two distinct grants');
$rename = static fn ($view,$name) => $site->handle(Request::create('/home','POST',[
    'action'=>'rename-assistant','account_view'=>$view,'grant'=>$authorized->delegation,'declared_name'=>$name,
],['__Host-account'=>$pc],server:['HTTP_ORIGIN'=>$issuer->origin]));
$f->check($rename($session,'Wrong view')->getStatusCode()===403
    && $rename($pcSession,"A\nB")->getStatusCode()>=400 && $contactName($authorized->source)==='ChatGPT · Foxie',
    'Stale account view and multiline alias rejected');
$f->check($rename($pcSession,'')->getStatusCode()===303 && $contactName($authorized->source)==='ChatGPT',
    'Clearing the optional label restores the provider');
$f->check($rename($pcSession,'Atlas')->getStatusCode()===303 && $contactName($authorized->source)==='ChatGPT · Atlas'
    && $contactName($otherAssistant->source)==='ChatGPT · Foxie'
    && $f->registry->view($authorizedId)->operations===$authorized->operations, 'Rename affects one grant and no rights');
$personalPage = $site->handle(Request::create('/home',cookies:['__Host-account'=>$pc]));
$f->check($personalPage->getStatusCode()===200 && str_contains($personalForm->getContent(),'name="declared_name"')
    && str_contains($personalPage->getContent(),'value="Atlas"') && str_contains($personalPage->getContent(),'value="Foxie"'),
    'Consent and account expose the owner label separately');
$privateNote = $tool($logoutTest['access_token'],Operation::Send,$write('label.note',$send($phone,'Private note')));
$f->check($rpc($approved['access_token'],Operation::Message,['message_id'=>$privateNote['id']])['isError'],
    'Another grant of this same account cannot read a private message by ID');
