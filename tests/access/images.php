<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Http\Images;
use Sowapps\SoHub\Infrastructure\{Database, FilesystemImages, ImageStore};
use Sowapps\SoHub\Protocol\Operation;
use Symfony\Component\HttpFoundation\Request;

$dir = sys_get_temp_dir().'/sohub-test-'.bin2hex(random_bytes(12));
mkdir($dir, 0700);
file_put_contents($dir.'/key', random_bytes(32));
putenv('SOHUB_IMAGE_DIR='.$dir);
putenv('SOHUB_AUDIT_KEY_FILE='.$dir.'/key');
try {
    $run = $f->id('image.run');
    $imageSession = $call(Operation::Register, ['images'=>true, 'steering'=>true, 'instance'=>$run,
        'sharing'=>true, 'outbound'=>true] + $registration, bearer:$key);
    $target = $imageSession['contact_point_id'];
    $guide = ['target' => ['kind' => 'contact_point', 'id' => $active['contact_point_id']],
        'content' => ['timing' => 'steer'] + $text('Follow up')];
    $call(Operation::Send, $guide, 409);
    $guide['target']['id'] = $target;
    $guidance = $call(Operation::Send, $guide, 202, request:$f->id('guide.send'));
    unset($guide['content']['timing']);
    $call(Operation::Send, $guide, 409, request:$f->id('guide.send'));
    $poll = $call(Operation::Poll, [], bearer:$key)['items'];
    $f->check($poll[0]['id'] === $guidance['deliveries'][0]['id'] && isset($poll[0]['guide_at']),
        'The assigned host can identify a guidance request without its body');
    $simulate($guidance, $run, $key);
    $image = $f->id('photo');
    $store = new Database($db);
    $files = new FilesystemImages();
    $images = new Images($store, $f, 'web', $files);
    $reader = new Images($store, $identity, 'api', $files);
    $photo = file_get_contents(__DIR__.'/../../web/icon-192.png');
    $phone = ['HTTP_X_SOHUB_VIEW' => $f->id('phone'), 'HTTP_AUTHORIZATION' => 'Bearer test-web-phone'];
    $headers = ['HTTP_ORIGIN' => $origin, 'CONTENT_TYPE' => 'application/octet-stream',
        'HTTP_X_SOHUB_TARGET' => $target, 'HTTP_X_SOHUB_DIGEST' => hash('sha256', $photo),
        'HTTP_X_SOHUB_SIZE' => strlen($photo), 'HTTP_X_SOHUB_OFFSET' => 0] + $phone;
    $put = function ($bytes, $status, $changes = [], $id = null) use ($headers, $images, $origin, $image, $f) {
        $response = $images->handle(Request::create($origin.'/app/images/'.($id ?? $image), 'POST',
            server: $changes + $headers, content: $bytes));
        $f->check($response->getStatusCode() === $status, 'Upload expected '.$status.' got '.$response->getStatusCode());
        return json_decode($response->getContent(), true)['offset'] ?? null;
    };
    $put($photo, 403, ['HTTP_ORIGIN' => 'https://other.example']);
    $put($photo, 403, ['HTTP_X_SOHUB_VIEW' => $f->id('other')]);
    $put($photo, 400, ['HTTP_X_SOHUB_TARGET' => $active['contact_point_id']]);
    $put($photo, 400, ['HTTP_X_SOHUB_DIGEST' => str_repeat('0', 64)]);
    $put('<svg/>', 400, ['HTTP_X_SOHUB_SIZE' => 6, 'HTTP_X_SOHUB_DIGEST' => hash('sha256', '<svg/>')]);
    $put($photo, 400, ['HTTP_X_SOHUB_SIZE' => 8388609]);
    $firstBytes = substr($photo, 0, 40);
    $put($firstBytes, 200);
    $f->check($put($firstBytes, 200) === 40, 'Lost response resumes at committed offset');
    $intent = ['target' => ['kind' => 'contact_point', 'id' => $target],
        'content' => ['images' => [$image]] + $text('Look at this')];
    $call(Operation::Send, $intent, 404);
    $put(substr($photo, 40), 200, ['HTTP_X_SOHUB_OFFSET' => 40]);
    $message = $call(Operation::Send, $intent, 202, request:$f->id('image.send'));
    $media = ['contact_point_id'=>$target, 'category'=>'media', 'sessions'=>'continuous'];
    $gallery = $call(Operation::History, ['query'=>'LOOK AT'] + $media);
    $f->check(array_column($gallery['items'], 'id') === [$message['id']]
        && $gallery['items'][0]['content']['images'] === [$image] && !isset($gallery['next_cursor']),
        'Gallery links only the matching image to its source message');
    $f->check(!$call(Operation::History, ['query'=>'%'] + $media)['items']
        && !$call(Operation::History, ['category'=>'interactions'] + $media)['items']
        && !$call(Operation::History, ['contact_point_id'=>$active['contact_point_id']] + $media)['items'],
        'No wildcard, category crossover or gallery from another contact with the same name');
    $call(Operation::Send, $intent, 200, request:$f->id('image.send'));
    $call(Operation::Send, $intent, 404);
    unset($intent['content']['images']);
    $call(Operation::Send, $intent, 409, request:$f->id('image.send'));
    $get = function ($server, $status, $ticket = '', $api = false) use ($reader, $images, $origin, $image, $f) {
        $response = ($api ? $reader : $images)->handle(Request::create($origin.'/images/'.$image.$ticket, server:$server));
        $f->check($response->getStatusCode() === $status, 'Download expected '.$status.' got '.$response->getStatusCode());
        return $response;
    };
    $ticket = '?ticket='.json_decode($get($phone, 200)->getContent())->ticket;
    $get($phone, 403, $ticket.'0');
    $get(['HTTP_X_SOHUB_VIEW' => $f->id('other'), 'HTTP_AUTHORIZATION' => 'Bearer test-web-other'], 404, $ticket);
    $delivery = $message['deliveries'][0];
    $dispatch = $effect(Operation::Dispatch, ['delivery_id' => $delivery['id'], 'instance' => $run],
        $delivery['revision'], $key);
    $hostHeaders = ['HTTP_AUTHORIZATION' => 'Bearer '.$key, 'HTTP_X_SOHUB_ATTEMPT' => $dispatch['attempt_id']];
    $get($hostHeaders, 403, $ticket, true);
    $get(['HTTP_AUTHORIZATION' => 'Bearer '.$otherHost['credential']] + $hostHeaders, 404, '', true);
    $link = '?ticket='.json_decode($get($hostHeaders, 200, '', true)->getContent())->ticket;
    $response = $get($hostHeaders, 200, $link, true);
    $uri = $response->headers->get('X-Accel-Redirect');
    $f->check($response->getContent() === '' && dirname($uri) === '/_sohub_images'
        && file_get_contents($dir.'/'.basename($uri)) === $photo, 'Private image intact');
    $effect(Operation::Acknowledge, ['delivery_id' => $delivery['id'], 'attempt_id' => $dispatch['attempt_id'],
        'evidence' => 'transmitted'], $dispatch['revision'], $key);
    $get($hostHeaders, 404, $link, true);
    $original = ['HTTP_X_SOHUB_ORIGINAL'=>$message['id']] + $hostHeaders;
    $get($original, 403, $link, true);
    $get(['HTTP_X_SOHUB_ORIGINAL'=>$guidance['id']] + $original, 404, '', true);
    $get(['HTTP_X_SOHUB_ATTEMPT'=>$f->id('another.attempt')] + $original, 404, '', true);
    $get(['HTTP_AUTHORIZATION'=>'Bearer '.$otherHost['credential']] + $original, 404, '', true);
    $get(['HTTP_X_SOHUB_ORIGINAL'=>$message['id']] + $phone, 400, $ticket);
    $recovery = '?ticket='.json_decode($get($original, 200, '', true)->getContent())->ticket;
    $restored = $get($original, 200, $recovery, true)->headers->get('X-Accel-Redirect');
    $f->check($restored === $uri && file_get_contents($dir.'/'.basename($restored)) === $photo,
        'Only the original message and attempt recover the complete authorized image');
    $put($firstBytes, 200, [], $f->id('unfinished'));
    $f->sql("UPDATE message_image SET created_at = now() - interval '25 hours'");
    (new ImageStore($store, $files))->purge();
    $f->check(count(glob($dir.'/*')) === 2, 'Only bound image and test key remain');
    $f->sql("UPDATE message SET content = content - 'images' WHERE id = ?", [$message['id']]);
    $f->check(!$call(Operation::History, $media)['items'], 'Erased image leaves the gallery before storage cleanup');
    $get($phone, 404, $ticket);
    $get($original, 404, $recovery, true);
    (new ImageStore($store, $files))->purge();
    $f->check(count(glob($dir.'/*')) === 1, 'Erased attachment purged');
    putenv('SOHUB_IMAGE_DIR');
    $put($photo, 403);
    require __DIR__.'/image-memory.php';
} finally {
    foreach (glob($dir.'/*') as $path) unlink($path);
    rmdir($dir);
}
