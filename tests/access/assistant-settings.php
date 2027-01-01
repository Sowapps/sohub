<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Symfony\Component\HttpFoundation\Request;

$settings = fn () => $f->sql('SELECT forms_allowed,documents_allowed,content_revision FROM assistant_channel
    WHERE consent_id=?',[$context->delegation])->fetch(PDO::FETCH_ASSOC);
$changeContent = fn ($action,$revision,$grant=null,$view=null) => $site->handle(Request::create('/home','POST',[
    'action'=>$action,'content_revision'=>$revision,'account_view'=>$view ?? $session,'grant'=>$grant ?? $context->delegation,
],['__Host-account'=>$login],server:['HTTP_ORIGIN'=>$issuer->origin]))->getStatusCode();
$initial = $settings()['content_revision'];
$f->check(!$settings()['forms_allowed'] && !$settings()['documents_allowed']
    && str_contains($accountPage(),'value="enable-forms"'),'Content needs fresh consent');
$f->check($changeContent('enable-forms',$initial,$org)===404
    && $changeContent('enable-forms',$initial,null,$org)===403,'Other grant or login refused');
$toggle = fn ($action) => $changeContent($action,$settings()['content_revision']);
$f->check($toggle('enable-forms')===303 && $changeContent('enable-documents',$initial)===409
    && $settings()['forms_allowed'] && !$settings()['documents_allowed'],'Refuse stale second tab');
$f->check($toggle('enable-documents')===303 && $toggle('disable-forms')===303
    && !$settings()['forms_allowed'] && $settings()['documents_allowed'],'Independent withdrawal');
$f->check($toggle('disable-documents')===303 && !$settings()['documents_allowed']
    && $identify($personal['access_token'])===$id,'Original token preserved');
