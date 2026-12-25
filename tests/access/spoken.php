<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

// Words while speaking: a personal choice on the server, inside what the installation offers.
use Symfony\Component\HttpFoundation\Request;

$spoken = new Sowapps\SoHub\Http\Dictation($f->registry, $f);
$choose = static fn (string $method, string $body = '', string $view = 'phone') => $spoken->handle(Request::create('/app/dictation/live', $method, server: [
    'HTTP_AUTHORIZATION' => 'Bearer test-web-phone', 'HTTP_X_SOHUB_VIEW' => $f->id($view)], content: $body));
$f->check(json_decode($choose('GET')->getContent(), true) === ['live' => true], 'Offered by default');
$f->check($choose('POST', '0')->getStatusCode() === 200 && json_decode($choose('GET')->getContent(), true) === ['live' => false], 'The choice is kept');
$f->check($choose('POST', 'yes')->getStatusCode() === 400, 'Any other value is refused');
$f->check($choose('POST', '1', 'other')->getStatusCode() === 403, 'Another view cannot change it');
putenv('SOHUB_DICTATION_LIVE=0');
$f->check($choose('GET')->getStatusCode() === 404, 'The installation can switch it off for everyone');
putenv('SOHUB_DICTATION_LIVE');
$choose('POST', '1');
