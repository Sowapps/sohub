<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Http\Web;
use Symfony\Component\HttpFoundation\Request;

$origin = 'https://hub.test';
$web = new Web($f->registry, $f, $origin);
$sync = static function (array $body, int $status = 204, string $actor = 'phone', array $headers = [])
    use ($web, $f, $origin): void {
    $response = $web->handle(Request::create($origin.'/app/device-profile','POST', server:$headers + [
        'HTTP_AUTHORIZATION'=>'Bearer test-web-'.$actor,'HTTP_ORIGIN'=>$origin,
        'HTTP_X_SOHUB_VIEW'=>$f->id($actor),'CONTENT_TYPE'=>'application/json',
    ], content:json_encode($body, JSON_THROW_ON_ERROR)));
    $f->check($response->getStatusCode() === $status,
        'Device sync expected '.$status.' received '.$response->getStatusCode());
};
$read = static fn (string $actor = 'phone') => $f->api($actor,'devices.list.v1',200)['result']['items'];
$f->check(!isset($read()[0]['profile']), 'Existing device starts with no report');
$report = ['client'=>'android','model'=>'Test phone','system'=>'Android 15','web_version'=>'v1.2.0-r28',
    'apk_version'=>'v1.2.0-r27','capabilities'=>['microphone','push'],'notifications'=>'granted'];
$sync($report);
$item = $read()[0];
$profile = $item['profile'];
$f->check($item['revision'] === 1 && !empty($profile['synced_at']) && $profile == $report + [
    'synced_at'=>$profile['synced_at'],'push_registered'=>false], 'Server observation without changing removal revision');
$f->check(!isset($read()[1]['profile']) && !array_column($read('other'),'profile'), 'No shared or foreign profile');
$f->check($read('limited') === [$item], 'A reader with one device sees only that report');
$sync($report,403,'limited');
$sync($report,403,'agent');
$sync($report,403, headers:['HTTP_X_SOHUB_VIEW'=>$f->id('other')]);
$sync($report,403, headers:['HTTP_ORIGIN'=>'https://other.test']);
$sync(['device_id'=>$f->id('shared')] + $report,400);
$sync(['endpoint'=>'sensitive'] + $report,400);
$f->sql('DELETE FROM allowed_device WHERE context_id=? AND device_id=?',[$f->id('phone'),$item['id']]);
$sync($report,403);
$f->check(!array_column($read(),'profile'),'Loss of the grant hides the profile');
$f->sql('INSERT INTO allowed_device VALUES (?,?,?)',[$f->id('home'),$f->id('phone'),$item['id']]);
$f->check($read()[0] === $item, 'Refusals leave the last report intact');
$f->sql('INSERT INTO web_push (fingerprint,context_id,sealed_endpoint) VALUES (?,?,?)',
    ['test-device',$f->id('phone'),'test-endpoint']);
$sync($report);
$registered = $read()[0]['profile'];
$f->check($registered['push_registered'] && !str_contains(json_encode($registered),'test-endpoint'),
    'Subscription presence without an endpoint or fingerprint');
$f->sql('DELETE FROM web_push WHERE fingerprint=?',['test-device']);
$sync(['client'=>'browser','capabilities'=>[],'web_version'=>'v1.2.0-r28','notifications'=>'denied']);
$replacement = $read()[0]['profile'];
$f->check(!array_intersect(['apk_version','model','system'],array_keys($replacement))
    && !$replacement['push_registered'] && $replacement['notifications'] === 'denied',
    'Do not invent an APK release or retain superseded fields');
