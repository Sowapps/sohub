<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Symfony\Component\HttpFoundation\Request;

$settings = fn () => $f->sql('SELECT forms_allowed,documents_allowed,content_revision FROM assistant_channel
    WHERE consent_id=?',[$context->delegation])->fetch(PDO::FETCH_ASSOC);
$changeContent = fn ($action,$revision,$grant=null,$view=null,$cookie=null) => $site->handle(Request::create('/home','POST',[
    'action'=>$action,'content_revision'=>$revision,'account_view'=>$view ?? $session,'grant'=>$grant ?? $context->delegation,
],['__Host-account'=>$cookie ?? $login],server:['HTTP_ORIGIN'=>$issuer->origin]))->getStatusCode();
// A second person in the same organization has a valid account and view.
// Even knowing the exact grant and current revision cannot authorize a change.
$otherLogin = bin2hex(random_bytes(24));
$otherView = $f->id('content.second.login');
$f->sql("INSERT INTO account (actor_id,email,name,password_hash) VALUES (?, 'second@example.org','Sam','disabled')",
    [$f->id('second')]);
$f->sql('INSERT INTO login_session (id,digest,actor_id,deadline) VALUES (?,?,?,?)',
    [$otherView,hash('sha256',$otherLogin),$f->id('second'),$until]);
$f->check($site->handle(Request::create('/home',cookies:['__Host-account'=>$otherLogin]))->getStatusCode()===200,
    'Second account can open its own settings');
$crossAccount = static function ($action) use ($f,$settings,$changeContent,$otherView,$otherLogin) {
    $prior = $settings();
    $f->check($changeContent($action,$prior['content_revision'],null,$otherView,$otherLogin)===404
        && $settings()===$prior,'Another valid account cannot '.$action);
};
$initial = $settings()['content_revision'];
$f->check(!$settings()['forms_allowed'] && !$settings()['documents_allowed']
    && str_contains($accountPage(),'value="enable-forms"'),'Content needs fresh consent');
$f->check($changeContent('enable-forms',$initial,$org)===404
    && $changeContent('enable-forms',$initial,null,$org)===403,'Other grant or login refused');
$toggle = fn ($action) => $changeContent($action,$settings()['content_revision']);
$crossAccount('enable-forms');
$crossAccount('enable-documents');
$f->check($toggle('enable-forms')===303 && $changeContent('enable-documents',$initial)===409
    && $settings()['forms_allowed'] && !$settings()['documents_allowed'],'Refuse stale second tab');
$crossAccount('disable-forms');
$f->check($toggle('enable-documents')===303 && $toggle('disable-forms')===303
    && !$settings()['forms_allowed'] && $settings()['documents_allowed'],'Independent withdrawal');
$crossAccount('disable-documents');
$f->check($toggle('disable-documents')===303 && !$settings()['documents_allowed']
    && $identify($personal['access_token'])===$id,'Original token preserved');
