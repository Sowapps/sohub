<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Http\Mcp\Transport;
use Sowapps\SoHub\Infrastructure\Database;
use Sowapps\SoHub\Infrastructure\McpSessions;
use Symfony\Component\HttpFoundation\Request;

// A short-lived loopback fixture. Never install this as a document root.
if (PHP_SAPI !== 'cli-server' || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1') {
    http_response_code(404);
    exit;
}
$secret = getenv('SOHUB_FIXTURE_KEY');
$schema = getenv('SOHUB_FIXTURE_SCHEMA');
// Chromium starts workers outside the page's extra-header context. Accept
// a fixture-specific cookie only for the script and the read-only view probe.
if ($secret && !getenv('TEST_PEM') && $_SERVER['REQUEST_METHOD']==='GET'
    && ($_SERVER['REQUEST_URI']==='/app/worker.js'
        || ($_SERVER['REQUEST_URI']==='/app/' && ($_SERVER['HTTP_X_SOHUB_CHECK'] ?? '')==='1'))
    && hash_equals(hash_hmac('sha256','phone-worker',$secret), $_COOKIE['fixture_worker'] ?? '')) {
    $_SERVER['HTTP_X_FIXTURE_KEY'] = $secret;
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer test-web-phone';
}
if (!$secret || !hash_equals($secret, $_SERVER['HTTP_X_FIXTURE_KEY'] ?? '')
    || !preg_match('/^test_[a-f0-9]{24}$/D', $schema)) {
    http_response_code(404);
    exit;
}
require dirname(__DIR__, 2).'/vendor/autoload.php';
require dirname(__DIR__).'/Fixture.php';

// One private server per schema. Reuse its loopback connection only after
// discarding session settings, prepared statements and temporary objects.
$db = new PDO(getenv('SOHUB_TEST_DSN'), getenv('PGUSER') ?: null, getenv('PGPASSWORD') ?: null,
    [PDO::ATTR_PERSISTENT => true]);
if ($db->inTransaction()) {
    $db->rollBack();
}
$db->exec('DISCARD ALL');
$db->exec("SET search_path TO $schema");
$fixture = new Fixture($db);
$fixture->ids = json_decode(getenv('SOHUB_FIXTURE_IDS'), true, flags: JSON_THROW_ON_ERROR);
$request = Request::createFromGlobals();
if (getenv('TEST_PEM')) {
    $store = new Database($db);
    $issuer = new \Sowapps\SoHub\Identity\Issuer($store, 'https://account.example.org', getenv('TEST_PEM'));
    $browser = new \Sowapps\SoHub\Identity\Browser($store, $issuer, 'https://hub.example.org', $fixture->id('hub'));
    $door = $request->headers->get('X-Test-Site') === $issuer->origin
        ? new \Sowapps\SoHub\Http\AccountSite($store, $issuer)
        : new \Sowapps\SoHub\Http\HubSite(new \Sowapps\SoHub\Http\Web($fixture->registry, $browser, $browser->origin,
            accountOrigin: $issuer->origin, enrollment: new \Sowapps\SoHub\Infrastructure\LocalEnrollment($fixture->registry)), $browser);
    $door->handle($request)->send();
    exit;
}
if (str_starts_with($request->getPathInfo(), "/app/")) {
    $request->cookies->set(\Sowapps\SoHub\Identity\Browser::COOKIE, hash('sha256', $secret));
    $web = new \Sowapps\SoHub\Http\Web($fixture->registry, $fixture, "http://127.0.0.1:".$_SERVER["SERVER_PORT"],
        enrollment: new \Sowapps\SoHub\Infrastructure\LocalEnrollment($fixture->registry));
    $web->handle($request)->send();
    exit;
}
$door = $request->getPathInfo() === '/mcp'
    ? new Transport($fixture->registry, $fixture, new McpSessions(new Database($db)), [])
    : $fixture->api;
$door->handle($request)->send();
