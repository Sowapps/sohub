<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';
require __DIR__.'/Fixture.php';

use Symfony\Component\HttpFoundation\Request;

[$schema, $ids, $write, $operation] = json_decode(fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
if (!preg_match('/^test_[a-f0-9]{24}$/D', $schema)) {
    throw new RuntimeException('Test schema required.');
}
$connection = new PDO(getenv('SOHUB_TEST_DSN'), getenv('PGUSER') ?: null, getenv('PGPASSWORD') ?: null);
$connection->exec("SET search_path TO $schema");
$fixture = new Fixture($connection);
$fixture->ids = $ids;
if ($operation === 'pair') {
    require __DIR__.'/Enrollment.php';
    $service = (new Enrollment($fixture))->service();
    echo "ready\n";
    if (fgets(STDIN) !== "go\n") {
        exit(1);
    }
    try {
        $service->consume($ids['phone'], $write['id'], $ids['test-candidate']);
        echo "[200,null]\n";
    } catch (\Sowapps\SoHub\Protocol\Fault $error) {
        echo json_encode([$error->status, null])."\n";
    }
    exit;
}
if (in_array($operation, ['remove_admin', 'remove_super'], true)) {
    $connection->beginTransaction();
    if ($operation === 'remove_admin') {
        $fixture->sql('DELETE FROM organization_administrator WHERE organization_id = ? AND actor_id = ?',
            [$ids['home'], $write['actor']]);
    } else {
        $fixture->sql('UPDATE person_access SET super_administrator = false WHERE actor_id = ?', [$write['actor']]);
    }
    echo "ready\n";
    if (fgets(STDIN) !== "go\n") {
        exit(1);
    }
    try {
        $connection->commit();
        echo "[200,null]\n";
    } catch (PDOException $error) {
        if ($error->getCode() !== '23514') {
            throw $error;
        }
        echo "[409,null]\n";
    }
    exit;
}
echo "ready\n";
if (fgets(STDIN) !== "go\n") {
    exit(1);
}
if ($operation === 'preferences') {
    $web = new \Sowapps\SoHub\Http\Web($fixture->registry, $fixture, 'https://hub.test');
    $response = $web->handle(Request::create('/app/preferences', 'POST', server: [
        'HTTP_AUTHORIZATION' => 'Bearer test-web-phone', 'CONTENT_TYPE' => 'application/json',
        'HTTP_X_SOHUB_VIEW' => $ids['phone'], 'HTTP_ORIGIN' => 'https://hub.test',
    ], content: json_encode($write, JSON_THROW_ON_ERROR)));
} else {
    $request = Request::create('/api/v1/'.$operation.'.v1', 'POST', server: [
        'HTTP_AUTHORIZATION' => 'Bearer test-api-'.($operation === 'messages.send' ? 'phone' : 'host'), 'CONTENT_TYPE' => 'application/json',
    ], content: json_encode($write, JSON_THROW_ON_ERROR));
    $response = $fixture->api->handle($request);
}
echo json_encode([$response->getStatusCode(), $response->getContent()], JSON_THROW_ON_ERROR)."\n";
