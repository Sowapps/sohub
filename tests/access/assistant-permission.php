<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Infrastructure\AssistantSubscriptions;
use Symfony\Component\HttpFoundation\Request;

$wakeForm = static function (string $action, string $reference, string $origin = 'https://account.example.org')
    use ($site, $login, $session) {
    return $site->handle(Request::create('/home', 'POST',
        ['action'=>$action, 'grant'=>$reference, 'account_view'=>$session],
        ['__Host-account'=>$login], server:['HTTP_ORIGIN'=>$origin]))->getStatusCode();
};
$accountPage = static fn () => $site->handle(Request::create('/home', cookies:['__Host-account'=>$login],
    server:['HTTP_ACCEPT_LANGUAGE'=>'fr']))->getContent();
$savedEvents = [];
foreach (['SOHUB_EVENT_CALLBACK_ORIGIN','SOHUB_PUSH_KEY'] as $name) $savedEvents[$name] = getenv($name);
try {
    putenv('SOHUB_PUSH_KEY');
    $ref = $context->delegation;
    $f->check(!str_contains($accountPage(), 'value="enable-events"') && $wakeForm('enable-events',$ref)===403,
        'No consent switch without a receiver policy');
    putenv('SOHUB_PUSH_KEY='.base64_encode(random_bytes(32)));
    putenv('SOHUB_EVENT_CALLBACK_ORIGIN=https://events.example.org');
    $eventsService = AssistantSubscriptions::configured($store);
    $f->check(str_contains($accountPage(), 'Autoriser le réveil') && !$eventsService->streams($context),
        'Existing grant starts without event access');
    $f->check($wakeForm('enable-events',$ref,'https://other.example.org')===403
        && $wakeForm('enable-events',$org)===404 && !$eventsService->streams($context), 'Reject wrong origin or grant');
    $f->check($wakeForm('enable-events',$ref)===303 && $eventsService->streams($context)===['personal']
        && str_contains($accountPage(), 'En attente d’abonnement'), 'Separate wake consent on existing account');
    $f->sql("INSERT INTO assistant_subscription (id,consent_id,stream,sealed,verified_at,expires_at)
        VALUES ('wake-fixture',?,'personal','fixture',now(),now()+interval '1 minute')",[$ref]);
    $f->check(str_contains($accountPage(), 'Abonnement personnel actif'), 'Existing subscription visible');
    putenv('SOHUB_PUSH_KEY');
    $f->check($wakeForm('disable-events',$ref)===303 && !$eventsService->streams($context)
        && !$f->sql('SELECT 1 FROM assistant_subscription WHERE consent_id=?',[$ref])->fetchColumn()
        && $identify($personal['access_token'])===$id && $context->source===$f->registry->view($id)->source,
        'Even without the service, withdrawal deletes the subscription and retains the original contact and token');
} finally {
    foreach ($savedEvents as $name=>$value) putenv($value===false ? $name : $name.'='.$value);
}
